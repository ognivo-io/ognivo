<?php

declare(strict_types=1);

namespace App\Services\Hypervisor;

use App\Enums\Vm\InstanceType;
use App\Exceptions\AccessConflictException;
use App\Services\Hypervisor\GuestOs\Contracts\GuestOsAdapterInterface;
use App\ValueObjects\Hypervisor\ComposedCloudConfig;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Composes cloud-init user-data and vendor-data per Spec Section 8.2, R5, and SC-2.
 */
final class CloudConfigComposer
{
    public const int MAX_USER_DATA_BYTES = 65536;

    /**
     * Validate tenant-supplied cloud-init user-data size and YAML structure when `#cloud-config` is used.
     *
     * @throws ValidationException When user-data exceeds 64 KB or `#cloud-config` fails safe YAML parsing.
     */
    public function validateTenantUserData(?string $tenantUserData): void
    {
        $this->inspectTenantUserData($tenantUserData);
    }

    /**
     * Compose final cloud-init user-data, vendor-data, and non-fatal warnings for an instance.
     *
     * @param  list<string>  $sshPublicKeys
     * @param  list<string>  $dnsServers
     *
     * @throws AccessConflictException When `#cloud-config` conflicts with managed fallback password access.
     * @throws ValidationException When user-data exceeds 64 KB or contains invalid `#cloud-config` YAML.
     */
    public function compose(
        ?string $tenantUserData,
        string $accessMethod,
        ?string $defaultUser,
        ?string $hashedPassword,
        array $sshPublicKeys,
        ?SshInstallSpec $sshInstallSpec = null,
        ?GuestOsAdapterInterface $osAdapter = null,
        InstanceType $instanceType = InstanceType::VirtualMachine,
        bool $isRoutedMode = false,
        ?string $ipv6Address = null,
        array $dnsServers = [],
        ?bool $sshPasswordAuth = null,
        ?GuestNetworkSpec $networkSpec = null,
        ?string $hostname = null,
    ): ComposedCloudConfig {
        if (! in_array($accessMethod, ['exec', 'cloud_init', 'none'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported guest access method: %s', $accessMethod));
        }

        $inspection = $this->inspectTenantUserData($tenantUserData);
        $isFallback = $accessMethod === 'cloud_init';
        $normalizedDefaultUser = $defaultUser !== null && trim($defaultUser) !== '' ? trim($defaultUser) : null;
        $normalizedHostname = $hostname !== null && trim($hostname) !== '' ? trim($hostname) : null;
        $passwordHash = $hashedPassword !== null && $hashedPassword !== '' ? $hashedPassword : null;
        $sshKeys = $this->normalizeStringList($sshPublicKeys);

        $warnings = [];
        $baseVendorData = $osAdapter?->buildVendorData($dnsServers, $instanceType, $networkSpec);
        $baseVendorData = ($baseVendorData !== null && $baseVendorData !== '') ? $baseVendorData : null;

        if ($inspection['has_content'] && ! $inspection['is_cloud_config']) {
            // Non-YAML payloads (#!/bin/sh, multipart, #include, template, gzip) stay verbatim;
            // all managed config is routed to vendor-data instead.
            $vendorData = $this->composeVendorDataForNonYaml(
                baseVendorData: $baseVendorData,
                isFallback: $isFallback,
                defaultUser: $normalizedDefaultUser,
                passwordHash: $passwordHash,
                sshKeys: $sshKeys,
                sshInstallSpec: $sshInstallSpec,
                osAdapter: $osAdapter,
                instanceType: $instanceType,
                isRoutedMode: $isRoutedMode,
                ipv6Address: $ipv6Address,
                warnings: $warnings,
                sshPasswordAuth: $sshPasswordAuth,
                hostname: $normalizedHostname,
            );

            return new ComposedCloudConfig(
                userData: $tenantUserData,
                vendorData: $vendorData,
                warnings: array_values(array_unique($warnings)),
            );
        }

        $userData = $tenantUserData;
        $result = null;

        if ($isFallback) {
            $result = $this->applyFallbackConfig(
                data: $inspection['data'],
                defaultUser: $normalizedDefaultUser,
                passwordHash: $passwordHash,
                sshKeys: $sshKeys,
                sshInstallSpec: $sshInstallSpec,
                osAdapter: $osAdapter,
                warnings: $warnings,
                sshPasswordAuth: $sshPasswordAuth,
            );

            if ($result['modified']) {
                $userData = $this->dumpCloudConfigYaml($result['data']);
            }
        } elseif ($inspection['is_cloud_config']) {
            $this->collectNonMutatingWarnings($inspection['data'], $normalizedDefaultUser, $warnings);
        }

        if ($isRoutedMode && $osAdapter !== null) {
            $routedMerged = $osAdapter->mergeRoutedUserData($userData, $instanceType, $ipv6Address);
            if ($userData !== null || $routedMerged !== '') {
                $userData = $routedMerged;
            }
        }

        $vendorData = $this->composeAuthoritativeLinuxVendorData(
            baseVendorData: $baseVendorData,
            osAdapter: $osAdapter,
            hostname: $normalizedHostname,
            defaultUser: $normalizedDefaultUser,
            tenantData: $inspection['is_cloud_config'] ? $inspection['data'] : [],
            userDataDefinesUsers: ($result !== null && isset($result['data']['users']))
                || ($inspection['is_cloud_config'] && array_key_exists('users', $inspection['data']) && $inspection['data']['users'] !== null),
            userDataDefinesDisableRoot: ($result !== null && array_key_exists('disable_root', $result['data']))
                || ($inspection['is_cloud_config'] && array_key_exists('disable_root', $inspection['data'])),
        );

        return new ComposedCloudConfig(
            userData: $userData,
            vendorData: $vendorData,
            warnings: array_values(array_unique($warnings)),
        );
    }

    /**
     * Validate size and classify/parse tenant user-data without executing YAML object or PHP constant tags.
     *
     * @return array{has_content: bool, is_cloud_config: bool, data: array<string, mixed>}
     */
    private function inspectTenantUserData(?string $tenantUserData): array
    {
        if ($tenantUserData === null || $tenantUserData === '') {
            return ['has_content' => false, 'is_cloud_config' => false, 'data' => []];
        }

        if (strlen($tenantUserData) > self::MAX_USER_DATA_BYTES) {
            throw ValidationException::withMessages([
                'cloud_init.user-data' => [sprintf('Cloud-init user-data must not exceed %d bytes.', self::MAX_USER_DATA_BYTES)],
            ]);
        }

        if (trim($tenantUserData) === '') {
            return ['has_content' => false, 'is_cloud_config' => false, 'data' => []];
        }

        if (! $this->isCloudConfigHeader($tenantUserData)) {
            return ['has_content' => true, 'is_cloud_config' => false, 'data' => []];
        }

        return [
            'has_content' => true,
            'is_cloud_config' => true,
            'data' => $this->parseCloudConfigYaml($tenantUserData),
        ];
    }

    private function isCloudConfigHeader(string $content): bool
    {
        return preg_match('/^#cloud-config(?:[ \t\r\n]|$)/', ltrim($content)) === 1;
    }

    /**
     * Safely parse a `#cloud-config` YAML payload into an associative mapping.
     *
     * @return array<string, mixed>
     */
    private function parseCloudConfigYaml(string $content): array
    {
        $trimmed = ltrim($content);
        $body = preg_replace('/^#cloud-config[^\r\n]*(?:\r?\n|$)/', '', $trimmed) ?? '';

        if (trim($body) === '') {
            return [];
        }

        try {
            $parsed = Yaml::parse($body, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $e) {
            throw ValidationException::withMessages([
                'cloud_init.user-data' => ['Invalid cloud-init user-data YAML: '.$e->getMessage()],
            ]);
        }

        if ($parsed === null) {
            return [];
        }

        if (! is_array($parsed) || ($parsed !== [] && array_is_list($parsed))) {
            throw ValidationException::withMessages([
                'cloud_init.user-data' => ['Cloud-init user-data must be a YAML mapping.'],
            ]);
        }

        $normalized = [];
        foreach ($parsed as $key => $value) {
            if (! is_string($key)) {
                throw ValidationException::withMessages([
                    'cloud_init.user-data' => ['Cloud-init user-data top-level keys must be strings.'],
                ]);
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function dumpCloudConfigYaml(array $data): string
    {
        return "#cloud-config\n".Yaml::dump($data, inline: 10, indent: 2, flags: Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
    }

    /**
     * Merge fallback access credentials and SSH install steps into a `#cloud-config` mapping.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $sshKeys
     * @param  list<string>  $warnings
     * @return array{data: array<string, mixed>, modified: bool}
     */
    private function applyFallbackConfig(
        array $data,
        ?string $defaultUser,
        ?string $passwordHash,
        array $sshKeys,
        ?SshInstallSpec $sshInstallSpec,
        ?GuestOsAdapterInterface $osAdapter,
        array &$warnings,
        ?bool $sshPasswordAuth = null,
    ): array {
        if (array_key_exists('ssh_pwauth', $data) && $this->isYamlBooleanFalse($data['ssh_pwauth']) && $passwordHash !== null) {
            throw new AccessConflictException(
                'ssh_pwauth is disabled in cloud-init user-data, which conflicts with setting a password.',
                'password',
            );
        }

        if (array_key_exists('disable_root', $data) && $this->isYamlBooleanTrue($data['disable_root']) && $defaultUser === 'root') {
            $warnings[] = 'root_ssh_disabled';
        }

        $modified = false;
        $credentialsApplied = false;
        $hasCredentials = $passwordHash !== null || $sshKeys !== [];

        if (! array_key_exists('users', $data) || $data['users'] === null) {
            if ($hasCredentials) {
                if ($defaultUser !== null) {
                    $data['users'] = [$this->buildUserEntry($defaultUser, $passwordHash, $sshKeys, $osAdapter)];
                    if ($defaultUser === 'root' && ! array_key_exists('disable_root', $data)) {
                        $data['disable_root'] = false;
                    }
                } else {
                    $this->applyTopLevelCredentials($data, $passwordHash, $sshKeys);
                }
                $credentialsApplied = true;
                $modified = true;
            }
        } else {
            if (! is_array($data['users'])) {
                throw ValidationException::withMessages([
                    'cloud_init.user-data' => ['Cloud-init users entry must be a YAML list.'],
                ]);
            }

            $users = array_values($data['users']);
            $matchedIndex = $defaultUser !== null ? $this->findUserEntryIndex($users, $defaultUser) : null;
            $hasDefaultToken = $this->findUserEntryIndex($users, 'default') !== null;

            if ($matchedIndex !== null) {
                $existingEntry = $users[$matchedIndex];
                if ($hasCredentials) {
                    $users[$matchedIndex] = $this->mergeMatchedUserEntry(
                        $existingEntry,
                        (string) $defaultUser,
                        $passwordHash,
                        $sshKeys,
                        $osAdapter,
                    );
                    $data['users'] = $users;
                    $credentialsApplied = true;
                    $modified = true;
                }
            } elseif ($hasDefaultToken) {
                if ($hasCredentials) {
                    if ($defaultUser !== null) {
                        $users[] = $this->buildUserEntry($defaultUser, $passwordHash, $sshKeys, $osAdapter);
                        $data['users'] = $users;
                    } else {
                        $this->applyTopLevelCredentials($data, $passwordHash, $sshKeys);
                    }
                    $credentialsApplied = true;
                    $modified = true;
                }
            } else {
                $warnings[] = 'default_user_missing';
            }
        }

        if ($credentialsApplied && ! array_key_exists('ssh_pwauth', $data)) {
            $data['ssh_pwauth'] = $sshPasswordAuth ?? ($passwordHash !== null);
        }

        if ($credentialsApplied && $defaultUser === 'root' && ! array_key_exists('disable_root', $data)) {
            $data['disable_root'] = false;
            $modified = true;
        }

        if (
            $credentialsApplied
            && $defaultUser !== null
            && $defaultUser !== 'root'
            && $passwordHash !== null
            && $osAdapter?->family() === 'suse'
        ) {
            $existingFiles = isset($data['write_files']) && is_array($data['write_files'])
                ? array_values($data['write_files'])
                : [];
            $existingFiles[] = [
                'path' => '/etc/sudoers.d/99-ognivo-access',
                'permissions' => '0440',
                'content' => sprintf(
                    "Defaults:%s !targetpw, !rootpw, !runaspw\n%s ALL=(ALL:ALL) ALL\n",
                    $defaultUser,
                    $defaultUser,
                ),
            ];
            $data['write_files'] = $existingFiles;
            $modified = true;
        }

        if ($sshInstallSpec !== null) {
            if ($sshInstallSpec->packages !== []) {
                $existingPackages = isset($data['packages']) && is_array($data['packages'])
                    ? array_values($data['packages'])
                    : [];
                $data['packages'] = $this->mergeUniqueList($existingPackages, $sshInstallSpec->packages);
                $modified = true;
            }

            if ($sshInstallSpec->cloudInitRuncmd !== []) {
                $existingRuncmd = isset($data['runcmd']) && is_array($data['runcmd'])
                    ? array_values($data['runcmd'])
                    : [];
                $data['runcmd'] = array_merge($existingRuncmd, $sshInstallSpec->cloudInitRuncmd);
                $modified = true;
            }
        }

        return ['data' => $data, 'modified' => $modified];
    }

    /**
     * Inspect `#cloud-config` for non-fatal access warnings without mutating data or throwing conflicts.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $warnings
     */
    private function collectNonMutatingWarnings(array $data, ?string $defaultUser, array &$warnings): void
    {
        if (array_key_exists('disable_root', $data) && $this->isYamlBooleanTrue($data['disable_root']) && $defaultUser === 'root') {
            $warnings[] = 'root_ssh_disabled';
        }

        if (array_key_exists('users', $data) && is_array($data['users'])) {
            $users = array_values($data['users']);
            $hasDefault = $this->findUserEntryIndex($users, 'default') !== null;
            $hasTargetUser = $defaultUser !== null && $this->findUserEntryIndex($users, $defaultUser) !== null;

            if (! $hasDefault && ! $hasTargetUser) {
                $warnings[] = 'default_user_missing';
            }
        }
    }

    /**
     * Compose vendor-data when tenant user-data is non-YAML (shell script, multipart, template, gzip, etc.).
     *
     * @param  list<string>  $sshKeys
     * @param  list<string>  $warnings
     */
    private function composeVendorDataForNonYaml(
        ?string $baseVendorData,
        bool $isFallback,
        ?string $defaultUser,
        ?string $passwordHash,
        array $sshKeys,
        ?SshInstallSpec $sshInstallSpec,
        ?GuestOsAdapterInterface $osAdapter,
        InstanceType $instanceType,
        bool $isRoutedMode,
        ?string $ipv6Address,
        array &$warnings,
        ?bool $sshPasswordAuth = null,
        ?string $hostname = null,
    ): ?string {
        $managedData = [];

        if ($isFallback) {
            $fallback = $this->applyFallbackConfig(
                data: [],
                defaultUser: $defaultUser,
                passwordHash: $passwordHash,
                sshKeys: $sshKeys,
                sshInstallSpec: $sshInstallSpec,
                osAdapter: $osAdapter,
                warnings: $warnings,
                sshPasswordAuth: $sshPasswordAuth,
            );
            if ($fallback['modified']) {
                $managedData = $fallback['data'];
            }
        }

        if ($isRoutedMode && $osAdapter !== null) {
            $routedUserData = $osAdapter->mergeRoutedUserData(null, $instanceType, $ipv6Address);
            if ($routedUserData !== '' && $this->isCloudConfigHeader($routedUserData)) {
                $routedData = $this->parseCloudConfigYaml($routedUserData);
                $managedData = $this->mergeCloudConfigMappings($managedData, $routedData);
            }
        }

        if ($osAdapter !== null && $osAdapter->family() !== 'bsd') {
            if ($hostname !== null) {
                $managedData['hostname'] = $hostname;
                $managedData['preserve_hostname'] = false;
            }

            if ($defaultUser !== null && ! array_key_exists('users', $managedData)) {
                if ($defaultUser === 'root') {
                    $managedData['users'] = [];
                    if (! array_key_exists('disable_root', $managedData)) {
                        $managedData['disable_root'] = false;
                    }
                } else {
                    $managedData['users'] = [$this->buildVendorUserEntry($defaultUser, $osAdapter)];
                }
            }
        }

        if ($managedData === []) {
            return $baseVendorData;
        }

        if ($baseVendorData === null || ! $this->isCloudConfigHeader($baseVendorData)) {
            return $this->dumpCloudConfigYaml($managedData);
        }

        $baseMapping = $this->parseCloudConfigYaml($baseVendorData);
        $merged = $this->mergeCloudConfigMappings($baseMapping, $managedData);

        return $this->dumpCloudConfigYaml($merged);
    }

    /**
     * Merge authoritative Ognivo hostname and user defaults into Linux vendor-data to override guest cloud.cfg.
     *
     * @param  array<string, mixed>  $tenantData
     */
    private function composeAuthoritativeLinuxVendorData(
        ?string $baseVendorData,
        ?GuestOsAdapterInterface $osAdapter,
        ?string $hostname,
        ?string $defaultUser,
        array $tenantData,
        bool $userDataDefinesUsers,
        bool $userDataDefinesDisableRoot,
    ): ?string {
        if ($osAdapter === null || $osAdapter->family() === 'bsd') {
            return $baseVendorData;
        }

        $authoritative = [];

        $tenantDefinesHostname = array_key_exists('hostname', $tenantData)
            || array_key_exists('fqdn', $tenantData)
            || array_key_exists('preserve_hostname', $tenantData);

        if ($hostname !== null && ! $tenantDefinesHostname) {
            $authoritative['hostname'] = $hostname;
            $authoritative['preserve_hostname'] = false;
        }

        if ($defaultUser !== null && ! $userDataDefinesUsers) {
            if ($defaultUser === 'root') {
                $authoritative['users'] = [];
                if (! $userDataDefinesDisableRoot) {
                    $authoritative['disable_root'] = false;
                }
            } else {
                $authoritative['users'] = [$this->buildVendorUserEntry($defaultUser, $osAdapter)];
            }
        }

        if ($authoritative === []) {
            return $baseVendorData;
        }

        if ($baseVendorData === null || ! $this->isCloudConfigHeader($baseVendorData)) {
            return $this->dumpCloudConfigYaml($authoritative);
        }

        $baseMapping = $this->parseCloudConfigYaml($baseVendorData);

        return $this->dumpCloudConfigYaml($this->mergeCloudConfigMappings($baseMapping, $authoritative));
    }

    /**
     * Build an authoritative Linux user entry for vendor-data to suppress cloud.cfg's default user.
     *
     * @return array<string, mixed>
     */
    private function buildVendorUserEntry(string $defaultUser, GuestOsAdapterInterface $osAdapter): array
    {
        return [
            'name' => $defaultUser,
            'lock_passwd' => true,
            'groups' => [$osAdapter->sudoGroup()],
            'shell' => $osAdapter->defaultShell(),
        ];
    }

    /**
     * Build a cloud-init user mapping for `$defaultUser`.
     *
     * @param  list<string>  $sshKeys
     * @return array<string, mixed>
     */
    private function buildUserEntry(
        string $defaultUser,
        ?string $passwordHash,
        array $sshKeys,
        ?GuestOsAdapterInterface $osAdapter = null,
    ): array {
        $entry = [
            'name' => $defaultUser,
            'lock_passwd' => $passwordHash === null,
        ];

        if ($defaultUser !== 'root') {
            $entry['sudo'] = $this->sudoRule($passwordHash);
            $entry['groups'] = [$osAdapter?->sudoGroup() ?? 'sudo'];
            $entry['shell'] = $osAdapter?->defaultShell() ?? '/bin/bash';
        }

        if ($passwordHash !== null) {
            $entry['passwd'] = $passwordHash;
        }

        if ($sshKeys !== []) {
            $entry['ssh_authorized_keys'] = $sshKeys;
        }

        return $entry;
    }

    /**
     * Merge managed password and SSH keys into an existing matched entry in `users`.
     *
     * @param  list<string>  $sshKeys
     * @return array<string, mixed>
     */
    private function mergeMatchedUserEntry(
        mixed $existingEntry,
        string $defaultUser,
        ?string $passwordHash,
        array $sshKeys,
        ?GuestOsAdapterInterface $osAdapter = null,
    ): array {
        if (! is_array($existingEntry)) {
            return $this->buildUserEntry($defaultUser, $passwordHash, $sshKeys, $osAdapter);
        }

        $entry = [];
        foreach ($existingEntry as $key => $value) {
            if (is_string($key)) {
                $entry[$key] = $value;
            }
        }

        if ($passwordHash !== null && $this->hasExistingUserPassword($entry)) {
            throw new AccessConflictException(
                'cloud-init user-data already defines a password for the default user.',
                'password',
            );
        }

        if ($sshKeys !== []) {
            $existingKeys = [];
            if (isset($entry['ssh_authorized_keys']) && is_array($entry['ssh_authorized_keys'])) {
                $existingKeys = $this->normalizeStringList($entry['ssh_authorized_keys']);
            }
            $entry['ssh_authorized_keys'] = array_values(array_unique([...$existingKeys, ...$sshKeys]));
        }

        if ($passwordHash !== null) {
            $entry['passwd'] = $passwordHash;
            $entry['lock_passwd'] = false;
        }

        if ($defaultUser !== 'root' && ! array_key_exists('sudo', $entry)) {
            $entry['sudo'] = $this->sudoRule($passwordHash);
        }

        return $entry;
    }

    private function sudoRule(?string $passwordHash): string
    {
        return $passwordHash !== null ? 'ALL=(ALL:ALL) ALL' : 'ALL=(ALL) NOPASSWD:ALL';
    }

    /**
     * Apply SC-2 top-level credentials when `$defaultUser` is null.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $sshKeys
     */
    private function applyTopLevelCredentials(array &$data, ?string $passwordHash, array $sshKeys): void
    {
        if ($passwordHash !== null && $this->hasExistingTopLevelPassword($data)) {
            throw new AccessConflictException(
                'cloud-init user-data already defines a password for the default user.',
                'password',
            );
        }

        if ($sshKeys !== []) {
            $existingKeys = isset($data['ssh_authorized_keys']) && is_array($data['ssh_authorized_keys'])
                ? $this->normalizeStringList($data['ssh_authorized_keys'])
                : [];
            $data['ssh_authorized_keys'] = array_values(array_unique([...$existingKeys, ...$sshKeys]));
        }

        if ($passwordHash !== null) {
            $data['password'] = $passwordHash;
            $existingChpasswd = isset($data['chpasswd']) && is_array($data['chpasswd']) ? $data['chpasswd'] : [];
            $existingChpasswd['expire'] = false;
            $data['chpasswd'] = $existingChpasswd;
        }
    }

    /**
     * Merge two `#cloud-config` mappings while preserving list sections like write_files, packages, and runcmd.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overlay
     * @return array<string, mixed>
     */
    private function mergeCloudConfigMappings(array $base, array $overlay): array
    {
        $merged = $base;

        foreach ($overlay as $key => $value) {
            if ($key === 'packages' && is_array($value)) {
                $existing = isset($merged['packages']) && is_array($merged['packages'])
                    ? array_values($merged['packages'])
                    : [];
                $merged['packages'] = $this->mergeUniqueList($existing, array_values($value));

                continue;
            }

            if (($key === 'runcmd' || $key === 'write_files') && is_array($value)) {
                $merged[$key] = $this->appendMappingList($merged, (string) $key, array_values($value));

                continue;
            }

            if ($key === 'ssh_authorized_keys' && is_array($value)) {
                $existing = isset($merged['ssh_authorized_keys']) && is_array($merged['ssh_authorized_keys'])
                    ? $this->normalizeStringList($merged['ssh_authorized_keys'])
                    : [];
                $merged['ssh_authorized_keys'] = array_values(array_unique([...$existing, ...$this->normalizeStringList($value)]));

                continue;
            }

            $merged[$key] = $value;
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $mapping
     * @param  list<mixed>  $additions
     * @return list<mixed>
     */
    private function appendMappingList(array $mapping, string $key, array $additions): array
    {
        $existing = array_key_exists($key, $mapping) && is_array($mapping[$key])
            ? array_values($mapping[$key])
            : [];

        return array_merge($existing, $additions);
    }

    /**
     * Find the index of a string or mapping user entry matching `$username` in cloud-init `users`.
     *
     * @param  array<int, mixed>  $users
     */
    private function findUserEntryIndex(array $users, string $username): ?int
    {
        foreach ($users as $index => $entry) {
            if ($entry === $username) {
                return $index;
            }

            if (is_array($entry) && ($entry['name'] ?? null) === $username) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function hasExistingUserPassword(array $entry): bool
    {
        foreach (['passwd', 'hashed_passwd', 'plain_text_passwd'] as $key) {
            if (array_key_exists($key, $entry) && $entry[$key] !== null && $entry[$key] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function hasExistingTopLevelPassword(array $data): bool
    {
        foreach (['password', 'passwd', 'hashed_passwd', 'plain_text_passwd'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                return true;
            }
        }

        if (isset($data['chpasswd']) && is_array($data['chpasswd'])) {
            foreach (['list', 'users'] as $subKey) {
                if (isset($data['chpasswd'][$subKey]) && $data['chpasswd'][$subKey] !== '' && $data['chpasswd'][$subKey] !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isYamlBooleanFalse(mixed $value): bool
    {
        if ($value === false || $value === 0) {
            return true;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['false', 'no', 'off', '0'], true);
        }

        return false;
    }

    private function isYamlBooleanTrue(mixed $value): bool
    {
        if ($value === true || $value === 1) {
            return true;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['true', 'yes', 'on', '1'], true);
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private function normalizeStringList(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if (is_string($value) && $value !== '' && ! in_array($value, $result, true)) {
                $result[] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  list<mixed>  $existing
     * @param  list<mixed>  $additions
     * @return list<mixed>
     */
    private function mergeUniqueList(array $existing, array $additions): array
    {
        $result = [];
        foreach (array_merge($existing, $additions) as $item) {
            if (! in_array($item, $result, true)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
