import { request } from "./client";
import { SshKeyItem } from "./types";

/**
 * Customer SSH Public Keys API Methods.
 */
export const sshKeysApi = {
  /**
   * List all SSH public keys registered by the authenticated user.
   */
  async getSshKeys(
    options?: { signal?: AbortSignal }
  ): Promise<{ data: SshKeyItem[] }> {
    return request<{ data: SshKeyItem[] }>("/ssh-keys", {
      signal: options?.signal,
    });
  },

  /**
   * Register a validated OpenSSH public key for the authenticated user.
   */
  async createSshKey(payload: {
    name: string;
    public_key: string;
  }): Promise<{ message: string; ssh_key: SshKeyItem }> {
    return request<{ message: string; ssh_key: SshKeyItem }>("/ssh-keys", {
      method: "POST",
      body: JSON.stringify(payload),
    });
  },

  /**
   * Delete a stored SSH public key and remove its instance associations.
   */
  async deleteSshKey(id: number): Promise<{ message: string }> {
    return request<{ message: string }>(`/ssh-keys/${id}`, {
      method: "DELETE",
    });
  },
};
