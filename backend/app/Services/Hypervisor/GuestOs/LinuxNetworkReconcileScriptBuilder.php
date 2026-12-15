<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs;

use App\Enums\Vm\InstanceType;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;

/**
 * Builds the POSIX per-boot shell script that reconciles on-link routes and DNS across Linux network managers.
 */
final class LinuxNetworkReconcileScriptBuilder
{
    /**
     * Build the POSIX shell script for `/var/lib/cloud/scripts/per-boot/10-ognivo-net-reconcile.sh`.
     *
     * @param  array<string>|null  $dnsServers
     */
    public function build(
        string $primaryInterface,
        ?array $dnsServers,
        InstanceType $instanceType,
        ?GuestNetworkSpec $networkSpec,
    ): string {
        $dnsList = NetworkConstants::normalizeDnsServers($dnsServers);
        $isContainer = $instanceType->isContainer() ? '1' : '0';
        $isRouted = ($networkSpec !== null && $networkSpec->mode->isRouted()) ? '1' : '0';

        $v4Addr = '';
        $v4Prefix = '32';
        $gw4 = '';
        $v4OnLink = '0';
        $v6Addr = '';
        $v6Prefix = '128';
        $gw6 = '';
        $v6OnLink = '0';

        if ($networkSpec !== null) {
            foreach ($networkSpec->addresses as $address) {
                if ($address->family === 4) {
                    $v4Addr = $address->address;
                    $v4Prefix = (string) $address->prefix;
                    $gw4 = $address->gateway !== null && trim($address->gateway) !== ''
                        ? trim($address->gateway)
                        : ($networkSpec->mode->isRouted() ? NetworkConstants::ROUTED_GUEST_GATEWAY : '');
                    $v4OnLink = ($networkSpec->mode->isRouted() || $address->onLink) && $gw4 !== '' ? '1' : '0';
                } elseif ($address->family === 6) {
                    $v6Addr = $address->address;
                    $v6Prefix = (string) $address->prefix;
                    $gw6 = $address->gateway !== null && trim($address->gateway) !== ''
                        ? trim($address->gateway)
                        : ($networkSpec->mode->isRouted() ? NetworkConstants::ROUTED_GUEST_GATEWAY_V6 : '');
                    $v6OnLink = ($networkSpec->mode->isRouted() || $address->onLink) && $gw6 !== '' ? '1' : '0';
                }
            }
        } elseif ($isContainer === '1') {
            $gw4 = NetworkConstants::ROUTED_GUEST_GATEWAY;
            $v4OnLink = '1';
        }

        $hasAddrs = ($v4Addr !== '' || $v6Addr !== '') ? '1' : '0';
        $dnsLines = implode(' ', array_map($this->sanitizeNetworkToken(...), $dnsList));
        $iface = $this->sanitizeNetworkToken($primaryInterface);

        return implode("\n", [
            '#!/bin/sh',
            'set -u',
            '',
            sprintf('IFACE=%s', $iface),
            sprintf('IS_CONTAINER=%s', $isContainer),
            sprintf('IS_ROUTED=%s', $isRouted),
            sprintf('HAS_ADDRS=%s', $hasAddrs),
            sprintf('V4_ADDR=%s', $this->sanitizeNetworkToken($v4Addr)),
            sprintf('V4_PREFIX=%s', $v4Prefix),
            sprintf('GW4=%s', $this->sanitizeNetworkToken($gw4)),
            sprintf('V4_ONLINK=%s', $v4OnLink),
            sprintf('V6_ADDR=%s', $this->sanitizeNetworkToken($v6Addr)),
            sprintf('V6_PREFIX=%s', $v6Prefix),
            sprintf('GW6=%s', $this->sanitizeNetworkToken($gw6)),
            sprintf('V6_ONLINK=%s', $v6OnLink),
            sprintf('DNS_SERVERS="%s"', $dnsLines),
            '',
            '# 1. systemd-networkd: add GatewayOnLink=yes in 05-ognivo-<iface>.network',
            'CI_NET="/etc/systemd/network/10-cloud-init-${IFACE}.network"',
            'OG_NET="/etc/systemd/network/05-ognivo-${IFACE}.network"',
            'if [ -f "$CI_NET" ] && grep -q "^Gateway=" "$CI_NET" 2>/dev/null; then',
            '  TMP_NET=$(mktemp)',
            '  awk \'',
            '    /^\\[Route\\]/ { in_route=1; has_onlink=0; print; next }',
            '    /^\\[/ { in_route=0; print; next }',
            '    in_route && /^GatewayOnLink=/ { has_onlink=1; print; next }',
            '    in_route && /^Gateway=/ { print; if (!has_onlink) print "GatewayOnLink=yes"; next }',
            '    { print }',
            '  \' "$CI_NET" > "$TMP_NET"',
            '  if [ ! -f "$OG_NET" ] || ! cmp -s "$TMP_NET" "$OG_NET"; then',
            '    mv "$TMP_NET" "$OG_NET"',
            '    chmod 0644 "$OG_NET"',
            '    id systemd-network >/dev/null 2>&1 && chown systemd-network:systemd-network "$OG_NET" || true',
            '    if command -v networkctl >/dev/null 2>&1; then',
            '      networkctl reload >/dev/null 2>&1 || true',
            '      networkctl reconfigure "$IFACE" >/dev/null 2>&1 || systemctl restart systemd-networkd >/dev/null 2>&1 || true',
            '    fi',
            '  else',
            '    rm -f "$TMP_NET"',
            '  fi',
            'fi',
            '',
            '# 2. Netplan: apply if binary is present and default route is missing',
            'if command -v netplan >/dev/null 2>&1 && [ -f "/etc/netplan/50-cloud-init.yaml" ]; then',
            '  if { [ "$V4_ONLINK" = "1" ] && ! ip -4 route show default 2>/dev/null | grep -q .; } || { [ "$V6_ONLINK" = "1" ] && ! ip -6 route show default 2>/dev/null | grep -q .; }; then',
            '    netplan apply >/dev/null 2>&1 || true',
            '  fi',
            'fi',
            '',
            '# 3. NetworkManager: activate cloud-init connection in containers or when route is missing',
            'if command -v nmcli >/dev/null 2>&1 && systemctl is-active --quiet NetworkManager 2>/dev/null; then',
            '  if [ "$IS_CONTAINER" = "1" ] || { [ "$V4_ONLINK" = "1" ] && ! ip -4 route show default 2>/dev/null | grep -q .; }; then',
            '    nmcli connection up "cloud-init ${IFACE}" >/dev/null 2>&1 || true',
            '  fi',
            'fi',
            '',
            '# 4. SUSE wicked: ensure host route to gateway in ifroute-<iface>',
            'IFROUTE="/etc/sysconfig/network/ifroute-${IFACE}"',
            'if [ -f "$IFROUTE" ] && [ "$V4_ONLINK" = "1" ] && [ -n "$GW4" ]; then',
            '  if ! grep -q "^${GW4} " "$IFROUTE" 2>/dev/null; then',
            '    TMP_RT=$(mktemp)',
            '    printf "%s - 255.255.255.255 %s\\n" "$GW4" "$IFACE" > "$TMP_RT"',
            '    cat "$IFROUTE" >> "$TMP_RT"',
            '    mv "$TMP_RT" "$IFROUTE"',
            '    chmod 0644 "$IFROUTE"',
            '    if command -v wicked >/dev/null 2>&1 && systemctl is-active --quiet wicked 2>/dev/null; then',
            '      wicked ifreload "$IFACE" >/dev/null 2>&1 || true',
            '    fi',
            '  fi',
            'fi',
            '',
            '# 5. ifupdown(-ng) and Gentoo OpenRC netifrc persistence',
            'if [ -d /etc/network/if-up.d ] && { [ "$V4_ONLINK" = "1" ] || [ "$V6_ONLINK" = "1" ]; }; then',
            '  IFUP_HOOK="/etc/network/if-up.d/ognivo-onlink"',
            '  {',
            '    echo "#!/bin/sh"',
            '    echo "[ \\"\\${IFACE:-}\\" = \\"${IFACE}\\" ] || exit 0"',
            '    [ "$V4_ONLINK" = "1" ] && [ -n "$GW4" ] && echo "ip -4 route replace ${GW4}/32 dev ${IFACE} scope link 2>/dev/null || true" && echo "ip -4 route replace default via ${GW4} dev ${IFACE} onlink 2>/dev/null || ip -4 route replace default via ${GW4} dev ${IFACE} 2>/dev/null || true"',
            '    [ "$V6_ONLINK" = "1" ] && [ -n "$GW6" ] && [ "$IS_ROUTED" = "1" ] && echo "sysctl -qw net.ipv6.conf.${IFACE}.accept_ra=0 2>/dev/null || true"',
            '    [ "$V6_ONLINK" = "1" ] && [ -n "$GW6" ] && echo "ip -6 route replace default via ${GW6} dev ${IFACE} onlink 2>/dev/null || ip -6 route replace default via ${GW6} dev ${IFACE} 2>/dev/null || true"',
            '  } > "$IFUP_HOOK"',
            '  chmod 0755 "$IFUP_HOOK"',
            'fi',
            '',
            'if [ -f /etc/init.d/net.lo ] && [ ! -d /run/systemd/system ] && [ -d /etc/conf.d ] && [ "$HAS_ADDRS" = "1" ]; then',
            '  if ! grep -q "# ognivo-managed" /etc/conf.d/net 2>/dev/null; then',
            '    {',
            '      echo "# ognivo-managed"',
            '      CFG_LINE=""',
            '      [ -n "$V4_ADDR" ] && CFG_LINE="${V4_ADDR}/${V4_PREFIX}"',
            '      [ -n "$V6_ADDR" ] && CFG_LINE="${CFG_LINE:+${CFG_LINE}\\n}${V6_ADDR}/${V6_PREFIX}"',
            '      printf "config_%s=\\"\\n%b\\n\\"\\n" "$IFACE" "$CFG_LINE"',
            '      RT_LINE=""',
            '      [ "$V4_ONLINK" = "1" ] && [ -n "$GW4" ] && RT_LINE="-host ${GW4} dev ${IFACE}\\ndefault via ${GW4} dev ${IFACE}"',
            '      [ "$V6_ONLINK" = "1" ] && [ -n "$GW6" ] && RT_LINE="${RT_LINE:+${RT_LINE}\\n}default via ${GW6} dev ${IFACE}"',
            '      [ -n "$RT_LINE" ] && printf "routes_%s=\\"\\n%b\\n\\"\\n" "$IFACE" "$RT_LINE"',
            '    } >> /etc/conf.d/net',
            '    [ -x "/etc/init.d/net.${IFACE}" ] && "/etc/init.d/net.${IFACE}" restart >/dev/null 2>&1 || true',
            '  fi',
            'fi',
            '',
            '# 6. Kernel route fallback',
            'if [ "$V4_ONLINK" = "1" ] && [ -n "$GW4" ] && ! ip -4 route show default 2>/dev/null | grep -q .; then',
            '  ip -4 route replace "${GW4}/32" dev "$IFACE" scope link 2>/dev/null || true',
            '  ip -4 route replace default via "$GW4" dev "$IFACE" onlink 2>/dev/null || ip -4 route replace default via "$GW4" dev "$IFACE" 2>/dev/null || true',
            'fi',
            '',
            'if [ "$V6_ONLINK" = "1" ] && [ -n "$GW6" ]; then',
            '  [ "$IS_ROUTED" = "1" ] && sysctl -qw "net.ipv6.conf.${IFACE}.accept_ra=0" 2>/dev/null || true',
            '  if ! ip -6 route show default 2>/dev/null | grep -q .; then',
            '    ip -6 route replace default via "$GW6" dev "$IFACE" onlink 2>/dev/null || ip -6 route replace default via "$GW6" dev "$IFACE" 2>/dev/null || true',
            '  fi',
            'fi',
            '',
            '# 7. Safe /etc/resolv.conf fallback for containers without systemd-resolved',
            'if [ "$IS_CONTAINER" = "1" ] && [ -n "$DNS_SERVERS" ]; then',
            '  if ! systemctl is-active --quiet systemd-resolved 2>/dev/null && ! grep -qE "^[[:space:]]*nameserver[[:space:]]+" /etc/resolv.conf 2>/dev/null; then',
            '    : > /etc/resolv.conf',
            '    for ns in $DNS_SERVERS; do',
            '      printf "nameserver %s\\n" "$ns" >> /etc/resolv.conf',
            '    done',
            '  fi',
            'fi',
            '',
        ]);
    }

    private function sanitizeNetworkToken(string $token): string
    {
        if ($token === '') {
            return '';
        }

        return preg_match('/^[a-zA-Z0-9_.:-]+$/', $token) === 1
            ? $token
            : escapeshellarg($token);
    }
}
