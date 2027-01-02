import { describe, it } from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import vm from "node:vm";
import { fileURLToPath } from "node:url";
import React from "react";
import { renderToStaticMarkup } from "react-dom/server";
import ts from "typescript";
import * as lucideReact from "lucide-react";

import en from "../../../locale/en/index.ts";
import bg from "../../../locale/bg/index.ts";
import { interpolate } from "../../../src/lib/i18n/interpolate.ts";
import { ApiError } from "../../../src/lib/api/client.ts";
import type { HostNode, ImageItem, VirtualMachine } from "../../../src/lib/api/types.ts";
import {
  buildAccessSummary,
  buildAdvancedSummary,
  buildCreateVmPayload,
  buildFooterSummary,
  buildNetworkSummary,
  buildReinstallVmPayload,
  canConfigureCloudInit,
  canUseCustomResources,
  filterOsImages,
  isAccessConfigValid,
  isCloudInitNotAllowedError,
  resolveDefaultAccessSelection,
  shouldHidePlanSelection,
  shouldShowAdvancedSection,
  shouldShowNetworkSection,
} from "../../../src/components/vms/create/createVmHelpers.ts";

function loadReinstallVmModal(options: {
  isAdmin: boolean;
  allowTenantCloudInit: boolean;
}): React.ComponentType<{
  isOpen: boolean;
  vm: VirtualMachine | null;
  onClose: () => void;
}> {
  const modalPath = fileURLToPath(
    new URL("../../../src/components/vms/ReinstallVmModal.tsx", import.meta.url)
  );
  const moduleCache = new Map<string, unknown>();

  const resolveTsFile = (fromFile: string, specifier: string): string => {
    const baseDir = path.dirname(fromFile);
    const candidate = path.resolve(baseDir, specifier);
    const tries = [candidate, `${candidate}.tsx`, `${candidate}.ts`];
    for (const file of tries) {
      if (fs.existsSync(file) && fs.statSync(file).isFile()) {
        return file;
      }
    }
    throw new Error(`Cannot resolve relative import ${specifier} from ${fromFile}`);
  };

  const loadModule = (filePath: string): unknown => {
    if (moduleCache.has(filePath)) return moduleCache.get(filePath);
    const sourceText = fs.readFileSync(filePath, "utf8");
    const transpiled = ts.transpileModule(sourceText, {
      compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        target: ts.ScriptTarget.ES2020,
        jsx: ts.JsxEmit.React,
        esModuleInterop: true,
      },
    });
    const exportsObj: Record<string, unknown> = {};
    const moduleObj: { exports: unknown } = { exports: exportsObj };
    moduleCache.set(filePath, exportsObj);

    const customRequire = (specifier: string) => {
      if (specifier === "react") return React;
      if (specifier === "lucide-react") return lucideReact;
      if (specifier === "@/lib/api") {
        return {
          ApiError,
          api: {
            getImages: async () => ({ data: [] }),
            getSshKeys: async () => ({ data: [] }),
            createSshKey: async () => ({}),
            reinstall: async () => ({}),
          },
        };
      }
      if (specifier === "@/lib/auth/AuthContext") {
        return {
          useAuth: () => ({
            user: { id: 1 },
            isAdmin: options.isAdmin,
            allowTenantCloudInit: options.allowTenantCloudInit,
          }),
        };
      }
      if (specifier === "@/lib/hooks/useCachedFetch") {
        return loadModule(
          fileURLToPath(
            new URL("../../../src/lib/hooks/useCachedFetch.ts", import.meta.url)
          )
        );
      }
      if (specifier === "@/lib/i18n/I18nContext") {
        return {
          useI18n: () => ({
            locale: "en",
            preference: "en",
            setPreference: () => {},
            t: (key: string, params?: Record<string, string | number>) =>
              interpolate((en as Record<string, string>)[key] || key, params),
          }),
        };
      }
      if (specifier === "@/lib/toast/ToastContext") {
        return {
          useToast: () => ({
            toast: { success: () => {}, error: () => {}, info: () => {} },
          }),
        };
      }
      if (specifier === "@/lib/hooks/useModalEscape") {
        return { useModalEscape: () => {} };
      }
      if (specifier === "@/components/ui/Alert") {
        return {
          Alert: ({ children, title, variant = "info" }: { children?: unknown; title?: unknown; variant?: string }) =>
            React.createElement(
              "div",
              { role: variant === "error" ? "alert" : "status" },
              title ? React.createElement("p", null, title as React.ReactNode) : null,
              children as React.ReactNode
            ),
        };
      }
      if (specifier.startsWith(".")) {
        return loadModule(resolveTsFile(filePath, specifier));
      }
      throw new Error(`Unexpected import in ${filePath}: ${specifier}`);
    };

    const wrapper = vm.runInThisContext(
      `(function(exports, require, module) {\n${transpiled.outputText}\n})`
    ) as (
      exportsArg: Record<string, unknown>,
      requireArg: (specifier: string) => unknown,
      moduleArg: { exports: unknown }
    ) => void;

    wrapper(exportsObj, customRequire, moduleObj);
    moduleCache.set(filePath, moduleObj.exports);
    return moduleObj.exports;
  };

  return (loadModule(modalPath) as { ReinstallVmModal: React.ComponentType<{ isOpen: boolean; vm: VirtualMachine | null; onClose: () => void }> }).ReinstallVmModal;
}

describe("CreateVm Helpers, Visibility Rules, Summary Builders & Cloud-Init Gating", () => {
  describe("1. Section visibility rules", () => {
    const ipv4Host: HostNode = {
      id: 1,
      name: "node-v4",
      driver: "incus",
      is_active: true,
      total_cpu_cores: 8,
      total_ram_mb: 16384,
      ip_families_available: [4],
    };
    const dualStackHost: HostNode = {
      ...ipv4Host,
      id: 2,
      name: "node-v6",
      ip_families_available: [4, 6],
    };

    it("shows Network section only when selected host or active auto-select hosts support IPv6", () => {
      assert.equal(shouldShowNetworkSection(null, [ipv4Host]), false);
      assert.equal(shouldShowNetworkSection(1, [ipv4Host, dualStackHost]), false);
      assert.equal(shouldShowNetworkSection(2, [ipv4Host, dualStackHost]), true);
      assert.equal(shouldShowNetworkSection(null, [ipv4Host, dualStackHost]), true);
      assert.equal(
        shouldShowNetworkSection(null, [ipv4Host, { ...dualStackHost, is_active: false }]),
        false
      );
    });

    it("shows Advanced section for admins always, and for tenants only when allow_tenant_cloud_init is true", () => {
      assert.equal(canConfigureCloudInit(false, false), false);
      assert.equal(canConfigureCloudInit(false, undefined), false);
      assert.equal(canConfigureCloudInit(false, true), true);
      assert.equal(canConfigureCloudInit(true, false), true);
      assert.equal(canConfigureCloudInit(true, undefined), true);

      assert.equal(shouldShowAdvancedSection(false, false), false);
      assert.equal(shouldShowAdvancedSection(false, true), true);
      assert.equal(shouldShowAdvancedSection(true, false), true);
    });
  });

  describe("2. Summary builders", () => {
    it("builds live Access summary for Password and SSH key login methods", () => {
      assert.equal(
        buildAccessSummary({
          passwordMode: "generate",
          sshKeyCount: 2,
          defaultUser: "debian",
        }),
        "Generated password · user: debian"
      );
      assert.equal(
        buildAccessSummary({
          passwordMode: "custom",
          sshKeyCount: 1,
          defaultUser: "ubuntu",
        }),
        "Custom password · user: ubuntu"
      );
      assert.equal(
        buildAccessSummary({
          passwordMode: "none",
          sshKeyCount: 2,
          defaultUser: "debian",
        }),
        "SSH key (2) · password disabled · user: debian"
      );
      assert.equal(
        buildAccessSummary({
          passwordMode: "none",
          sshKeyCount: 0,
          defaultUser: null,
        }),
        "SSH key (0) · password disabled"
      );
    });

    it("builds Network and Advanced collapsed summaries", () => {
      assert.equal(buildNetworkSummary(false), "IPv4 only");
      assert.equal(buildNetworkSummary(true), "Dual-stack");

      assert.equal(buildAdvancedSummary(""), "None");
      assert.equal(buildAdvancedSummary("   \n  "), "None");
      assert.equal(buildAdvancedSummary("#cloud-config\npackages: [htop]"), "Custom user-data");
    });

    it("builds footer summary from osImage, vCPU, RAM, and password mode", () => {
      assert.equal(
        buildFooterSummary({
          osImage: "debian/13",
          vcpu: 2,
          ramMb: 4096,
          passwordMode: "generate",
        }),
        "debian/13 · 2 vCPU · 4 GiB · generated password"
      );
      assert.equal(
        buildFooterSummary({
          osImage: "alpine/3.20",
          vcpu: 1,
          ramMb: 512,
          passwordMode: "none",
        }),
        "alpine/3.20 · 1 vCPU · 512 MiB · SSH key only"
      );
      assert.equal(
        buildFooterSummary({
          osImage: "",
          vcpu: null,
          ramMb: null,
          passwordMode: "custom",
        }),
        "custom password"
      );
    });
  });

  describe("3. Cloud-init payload gating (Create & Reinstall)", () => {
    it("omits cloud_init from CreateVmPayload when tenant is not allowed", () => {
      const payload = buildCreateVmPayload({
        isAdmin: false,
        allowTenantCloudInit: false,
        useCustomResources: false,
        name: "web-01",
        osImage: "debian/13",
        selectedPlanId: 3,
        selectedHostId: 1,
        instanceType: "virtual-machine",
        cpuCores: 2,
        ramGb: 4,
        diskGb: 20,
        passwordMode: "generate",
        cloudInitUserData: "#cloud-config\nruncmd: [echo hi]",
      });
      assert.equal("cloud_init" in payload, false);
    });

    it("includes cloud_init in CreateVmPayload when tenant flag is enabled or user is admin", () => {
      const tenantPayload = buildCreateVmPayload({
        isAdmin: false,
        allowTenantCloudInit: true,
        useCustomResources: false,
        name: "web-02",
        osImage: "debian/13",
        selectedPlanId: 3,
        selectedHostId: 1,
        instanceType: "virtual-machine",
        cpuCores: 2,
        ramGb: 4,
        diskGb: 20,
        passwordMode: "generate",
        cloudInitUserData: "#cloud-config\n",
      });
      assert.deepStrictEqual(tenantPayload.cloud_init, { "user-data": "#cloud-config\n" });

      const adminPayload = buildCreateVmPayload({
        isAdmin: true,
        allowTenantCloudInit: false,
        useCustomResources: true,
        name: "admin-01",
        osImage: "debian/13",
        selectedPlanId: null,
        selectedHostId: 1,
        instanceType: "virtual-machine",
        cpuCores: 2,
        ramGb: 4,
        diskGb: 20,
        passwordMode: "generate",
        cloudInitUserData: "#cloud-config\n",
      });
      assert.deepStrictEqual(adminPayload.cloud_init, { "user-data": "#cloud-config\n" });
    });

    it("gates cloud_init in ReinstallVmPayload and ReinstallVmModal UI", () => {
      const blockedPayload = buildReinstallVmPayload({
        isAdmin: false,
        allowTenantCloudInit: false,
        osImage: "debian/13",
        sshKeyIds: [1],
        passwordMode: "generate",
        cloudInitUserData: "#cloud-config\n",
      });
      assert.equal("cloud_init" in blockedPayload, false);

      const allowedPayload = buildReinstallVmPayload({
        isAdmin: false,
        allowTenantCloudInit: true,
        osImage: "debian/13",
        sshKeyIds: [1],
        passwordMode: "generate",
        cloudInitUserData: "#cloud-config\n",
      });
      assert.deepStrictEqual(allowedPayload.cloud_init, { "user-data": "#cloud-config\n" });

      const sampleVm: VirtualMachine = {
        id: 1,
        user_id: 2,
        host_id: 1,
        name: "vm-01",
        incus_project: "tenant-2",
        instance_type: "virtual-machine",
        status: "running",
        cpu_cores: 2,
        ram_mb: 2048,
        disk_gb: 20,
        os_image: "debian/13",
        ipv4_address: "10.0.0.5",
        ipv6_address: null,
        created_at: "2026-12-04T00:00:00Z",
        updated_at: "2026-12-04T00:00:00Z",
      };

      const TenantBlockedReinstall = loadReinstallVmModal({
        isAdmin: false,
        allowTenantCloudInit: false,
      });
      const blockedHtml = renderToStaticMarkup(
        React.createElement(TenantBlockedReinstall, {
          isOpen: true,
          vm: sampleVm,
          onClose: () => {},
        })
      );
      assert.equal(blockedHtml.includes('data-testid="reinstall-vm-cloud-init-section"'), false);

      const TenantAllowedReinstall = loadReinstallVmModal({
        isAdmin: false,
        allowTenantCloudInit: true,
      });
      const allowedHtml = renderToStaticMarkup(
        React.createElement(TenantAllowedReinstall, {
          isOpen: true,
          vm: sampleVm,
          onClose: () => {},
        })
      );
      assert.ok(allowedHtml.includes('data-testid="reinstall-vm-cloud-init-section"'));
      assert.ok(allowedHtml.includes('data-testid="reinstall-vm-access-method-password"'));
      assert.ok(allowedHtml.includes('data-testid="reinstall-vm-access-method-ssh"'));
      assert.equal(allowedHtml.includes(en.accessPasswordModeNone), false);
    });
  });

  describe("4. Default selection, payload gating, access validation, CLOUD_INIT_NOT_SUPPORTED & i18n parity", () => {
    it("resolves default access method from loaded SSH keys (no keys -> password; keys -> ssh with highest id)", () => {
      assert.deepStrictEqual(resolveDefaultAccessSelection([]), {
        accessMethod: "password",
        selectedSshKeyIds: [],
      });

      assert.deepStrictEqual(
        resolveDefaultAccessSelection([
          { id: 3 },
          { id: 17 },
          { id: 9 },
        ]),
        {
          accessMethod: "ssh",
          selectedSshKeyIds: [17],
        }
      );

      assert.deepStrictEqual(resolveDefaultAccessSelection([{ id: 42 }]), {
        accessMethod: "ssh",
        selectedSshKeyIds: [42],
      });
    });

    it("gates ssh_key_ids and password strictly by active access method in Create and Reinstall payloads", () => {
      const generatedCreate = buildCreateVmPayload({
        isAdmin: false,
        useCustomResources: false,
        name: "pw-gen",
        osImage: "debian/13",
        selectedPlanId: 1,
        selectedHostId: 1,
        instanceType: "virtual-machine",
        cpuCores: 2,
        ramGb: 2,
        diskGb: 20,
        passwordMode: "generate",
        password: "stale-custom-password",
        sshKeyIds: [5, 8],
      });
      assert.equal(generatedCreate.password_mode, "generate");
      assert.equal("ssh_key_ids" in generatedCreate, false);
      assert.equal("password" in generatedCreate, false);

      const customCreate = buildCreateVmPayload({
        isAdmin: false,
        useCustomResources: false,
        name: "pw-custom",
        osImage: "debian/13",
        selectedPlanId: 1,
        selectedHostId: 1,
        instanceType: "virtual-machine",
        cpuCores: 2,
        ramGb: 2,
        diskGb: 20,
        passwordMode: "custom",
        password: "strong-password-123",
        sshKeyIds: [5, 8],
      });
      assert.equal(customCreate.password_mode, "custom");
      assert.equal(customCreate.password, "strong-password-123");
      assert.equal("ssh_key_ids" in customCreate, false);

      const sshCreate = buildCreateVmPayload({
        isAdmin: false,
        useCustomResources: false,
        name: "ssh-only",
        osImage: "debian/13",
        selectedPlanId: 1,
        selectedHostId: 1,
        instanceType: "virtual-machine",
        cpuCores: 2,
        ramGb: 2,
        diskGb: 20,
        passwordMode: "none",
        password: "stale-custom-password",
        sshKeyIds: [5, 8],
      });
      assert.equal(sshCreate.password_mode, "none");
      assert.deepStrictEqual(sshCreate.ssh_key_ids, [5, 8]);
      assert.equal("password" in sshCreate, false);

      const reinstallPw = buildReinstallVmPayload({
        isAdmin: false,
        osImage: "debian/13",
        sshKeyIds: [5, 8],
        passwordMode: "generate",
        customPassword: "stale-custom-password",
      });
      assert.equal(reinstallPw.password_mode, "generate");
      assert.deepStrictEqual(reinstallPw.ssh_key_ids, []);
      assert.equal("password" in reinstallPw, false);

      const reinstallSsh = buildReinstallVmPayload({
        isAdmin: false,
        osImage: "debian/13",
        sshKeyIds: [5, 8],
        passwordMode: "none",
        customPassword: "stale-custom-password",
      });
      assert.equal(reinstallSsh.password_mode, "none");
      assert.deepStrictEqual(reinstallSsh.ssh_key_ids, [5, 8]);
      assert.equal("password" in reinstallSsh, false);
    });

    it("validates access choices accurately", () => {
      assert.equal(
        isAccessConfigValid({
          passwordMode: "generate",
          customPassword: "",
          isSshServerAbsent: false,
          selectedSshKeyCount: 0,
        }),
        true
      );
      assert.equal(
        isAccessConfigValid({
          passwordMode: "custom",
          customPassword: "short",
          isSshServerAbsent: false,
          selectedSshKeyCount: 0,
        }),
        false
      );
      assert.equal(
        isAccessConfigValid({
          passwordMode: "custom",
          customPassword: "strong-password-123",
          isSshServerAbsent: true,
          selectedSshKeyCount: 0,
        }),
        true
      );
      assert.equal(
        isAccessConfigValid({
          passwordMode: "none",
          customPassword: "",
          isSshServerAbsent: false,
          selectedSshKeyCount: 0,
        }),
        false
      );
      assert.equal(
        isAccessConfigValid({
          passwordMode: "none",
          customPassword: "",
          isSshServerAbsent: true,
          selectedSshKeyCount: 2,
        }),
        false
      );
      assert.equal(
        isAccessConfigValid({
          passwordMode: "none",
          customPassword: "",
          isSshServerAbsent: false,
          selectedSshKeyCount: 1,
        }),
        true
      );
    });

    it("detects CLOUD_INIT_NOT_ALLOWED error code", () => {
      const apiErr = Object.assign(new ApiError(422, "Forbidden", { "cloud_init.user-data": ["Disabled"] }), {
        code: "CLOUD_INIT_NOT_ALLOWED",
      });
      assert.equal(isCloudInitNotAllowedError(apiErr), true);
      assert.equal(isCloudInitNotAllowedError({ code: "ACCESS_CONFLICT" }), false);
      assert.equal(isCloudInitNotAllowedError(null), false);
    });

    it("filters linux OS images by query across alias, name, and source", () => {
      const images: ImageItem[] = [
        {
          id: 1,
          name: "debian/13",
          alias: "Debian 13 Trixie",
          os_type: "linux",
          source: "images:debian/13",
          protocol: "simplestreams",
          enabled: true,
        },
        {
          id: 2,
          name: "ubuntu/24.04",
          alias: "Ubuntu Noble",
          os_type: "linux",
          source: "images:ubuntu/noble",
          protocol: "simplestreams",
          enabled: true,
        },
      ];
      assert.equal(filterOsImages(images, "").length, 2);
      assert.deepStrictEqual(
        filterOsImages(images, "trixie").map((i) => i.name),
        ["debian/13"]
      );
      assert.deepStrictEqual(
        filterOsImages(images, "noble").map((i) => i.name),
        ["ubuntu/24.04"]
      );
    });

    it("has non-empty en and bg translations for all new cloud-init and section keys", () => {
      const keys = [
        "tenantCloudInit",
        "tenantCloudInitDesc",
        "tenantCloudInitWarning",
        "accessCloudInitNotAllowedError",
        "accessCloudInitUnreachableWarning",
        "accessSshKeysShowAll",
        "accessSshKeysShowLess",
        "accessSummaryPasswordGenerate",
        "accessSummaryPasswordCustom",
        "accessSummaryPasswordNone",
        "accessSummaryPasswordDisabled",
        "accessSummarySshKeyCount",
        "accessSummarySshKeysCount",
        "accessSummarySshKeySingle",
        "accessSummaryDefaultUser",
        "accessLoginMethodLabel",
        "accessMethodPasswordTitle",
        "accessMethodPasswordDesc",
        "accessMethodSshTitle",
        "accessMethodSshDesc",
        "accessMethodSshDisabledHint",
        "accessSetCustomPasswordToggle",
        "accessGeneratePasswordNote",
        "accessSshPasswordDisabledHint",
        "accessAddSshKeyToggle",
        "accessAddSshKeyHide",
        "accessSshKeyInlineSave",
        "accessSshKeyInlineSaving",
        "accessSshKeysSelectRequiredHint",
        "networkSectionTitle",
        "networkSummaryIpv4Only",
        "networkSummaryDualStack",
        "advancedSectionTitle",
        "advancedSummaryNone",
        "advancedSummaryCustom",
        "osImageSearchPlaceholder",
        "osImageSearchEmpty",
        "summaryVcpu",
        "summaryPasswordGenerated",
        "summaryPasswordCustom",
        "summaryPasswordSshOnly",
        "tenantCustomResources",
        "tenantCustomResourcesDesc",
      ];
      const enDict = en as Record<string, string>;
      const bgDict = bg as Record<string, string>;
      for (const key of keys) {
        assert.ok(enDict[key]?.trim().length > 0, `Missing EN key: ${key}`);
        assert.ok(bgDict[key]?.trim().length > 0, `Missing BG key: ${key}`);
      }
    });

    it("gates custom resources by admin or allowTenantCustomResources and hides plans when none exist", () => {
      assert.equal(canUseCustomResources(false, false), false);
      assert.equal(canUseCustomResources(false, true), true);
      assert.equal(canUseCustomResources(true, false), true);

      assert.equal(shouldHidePlanSelection(false, null, 0, true), true);
      assert.equal(shouldHidePlanSelection(false, null, 1, true), false);
      assert.equal(shouldHidePlanSelection(false, null, 0, false), false);
      assert.equal(shouldHidePlanSelection(true, null, 0, true), false);

      const tenantCustomPayload = buildCreateVmPayload({
        isAdmin: false,
        allowTenantCustomResources: true,
        useCustomResources: true,
        name: "tenant-custom",
        osImage: "ubuntu/24.04",
        selectedPlanId: null,
        selectedHostId: 5,
        selectedStoragePoolId: 9,
        instanceType: "container",
        cpuCores: 2,
        ramGb: 4,
        diskGb: 25,
      });
      assert.equal(tenantCustomPayload.host_id, 5);
      assert.equal("host_storage_pool_id" in tenantCustomPayload, false);
      assert.ok("cpu_cores" in tenantCustomPayload);
      assert.equal(tenantCustomPayload.cpu_cores, 2);
      assert.equal(tenantCustomPayload.ram_mb, 4096);
    });
  });
});
