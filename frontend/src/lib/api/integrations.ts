import { request } from "./client";
import type {
  CreateServiceTokenPayload,
  CreateServiceTokenResponse,
  CreateWebhookEndpointPayload,
  CreateWebhookEndpointResponse,
  ServiceTokenItem,
  UpdateServiceTokenPayload,
  UpdateWebhookEndpointPayload,
  WebhookDeliveryItem,
  WebhookEndpointItem,
} from "./types";

/**
 * Administrative API client for external ServiceToken and WebhookEndpoint management.
 */
export const integrationsApi = {
  async getServiceTokens(options?: { signal?: AbortSignal }): Promise<{ data: ServiceTokenItem[] }> {
    return request<{ data: ServiceTokenItem[] }>("/service-tokens", {
      signal: options?.signal,
    });
  },

  async createServiceToken(payload: CreateServiceTokenPayload): Promise<CreateServiceTokenResponse> {
    return request<CreateServiceTokenResponse>("/service-tokens", {
      method: "POST",
      body: JSON.stringify(payload),
    });
  },

  async updateServiceToken(
    id: number,
    payload: UpdateServiceTokenPayload
  ): Promise<{ token: ServiceTokenItem }> {
    return request<{ token: ServiceTokenItem }>(`/service-tokens/${id}`, {
      method: "PATCH",
      body: JSON.stringify(payload),
    });
  },

  async revokeServiceToken(id: number): Promise<{ message: string; token: ServiceTokenItem }> {
    return request<{ message: string; token: ServiceTokenItem }>(`/service-tokens/${id}`, {
      method: "DELETE",
    });
  },

  async getWebhookEndpoints(options?: { signal?: AbortSignal }): Promise<{ data: WebhookEndpointItem[] }> {
    return request<{ data: WebhookEndpointItem[] }>("/webhooks", {
      signal: options?.signal,
    });
  },

  async createWebhookEndpoint(
    payload: CreateWebhookEndpointPayload
  ): Promise<CreateWebhookEndpointResponse> {
    return request<CreateWebhookEndpointResponse>("/webhooks", {
      method: "POST",
      body: JSON.stringify(payload),
    });
  },

  async updateWebhookEndpoint(
    id: number,
    payload: UpdateWebhookEndpointPayload
  ): Promise<{ data: WebhookEndpointItem }> {
    return request<{ data: WebhookEndpointItem }>(`/webhooks/${id}`, {
      method: "PATCH",
      body: JSON.stringify(payload),
    });
  },

  async deleteWebhookEndpoint(id: number): Promise<{ message: string }> {
    return request<{ message: string }>(`/webhooks/${id}`, {
      method: "DELETE",
    });
  },

  async rotateWebhookSecret(id: number): Promise<CreateWebhookEndpointResponse> {
    return request<CreateWebhookEndpointResponse>(`/webhooks/${id}/rotate-secret`, {
      method: "POST",
    });
  },

  async getWebhookDeliveries(
    id: number,
    page = 1
  ): Promise<{ data: WebhookDeliveryItem[]; meta: { current_page: number; last_page: number; per_page: number; total: number } }> {
    return request<{
      data: WebhookDeliveryItem[];
      meta: { current_page: number; last_page: number; per_page: number; total: number };
    }>(`/webhooks/${id}/deliveries?page=${page}`);
  },

  async testWebhookEndpoint(id: number): Promise<{ message: string; delivery_id: number }> {
    return request<{ message: string; delivery_id: number }>(`/webhooks/${id}/test`, {
      method: "POST",
    });
  },
};
