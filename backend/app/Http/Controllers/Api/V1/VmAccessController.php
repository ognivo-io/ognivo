<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vm\ResetVmPasswordRequest;
use App\Http\Requests\Vm\UpdateVmSshKeysRequest;
use App\Http\Resources\VirtualMachineResource;
use App\Models\VirtualMachine;
use App\Services\Access\VmAccessService;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Put;

/**
 * Controller handling post-creation guest access mutations (password reset, SSH key sync, and retry).
 */
final class VmAccessController extends Controller
{
    public function __construct(
        private readonly VmAccessService $accessService,
    ) {}

    /**
     * Reset the guest OS password for a running exec-capable virtual machine or container.
     */
    #[Post(
        'vms/{virtualMachine}/access/password',
        name: 'vms.access.password',
        middleware: ['auth:sanctum', 'active', 'throttle:vm-access-password-reset', 'idempotency:redact=generated_password'],
    )]
    public function resetPassword(ResetVmPasswordRequest $request, VirtualMachine $virtualMachine): JsonResponse
    {
        Gate::authorize('executeAction', $virtualMachine);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();
        $passwordMode = Cast::string($validated['password_mode'] ?? 'generate');
        $rawPassword = $validated['password'] ?? null;
        $customPassword = is_string($rawPassword) && $rawPassword !== '' ? $rawPassword : null;

        ['vm' => $vm, 'generated_password' => $generatedPassword] = $this->accessService->resetPassword(
            $virtualMachine,
            $passwordMode,
            $customPassword,
        );

        $payload = [
            'message' => Cast::string(__('messages.vm.password_reset_succeeded')),
            'virtual_machine' => new VirtualMachineResource($vm),
        ];

        if ($generatedPassword !== null) {
            $payload['generated_password'] = $generatedPassword;

            return response()->json($payload, 200)->header('Cache-Control', 'no-store');
        }

        return response()->json($payload, 200);
    }

    /**
     * Synchronize the Ognivo-managed SSH authorized_keys block and attached SSH keys for an instance.
     */
    #[Put(
        'vms/{virtualMachine}/access/ssh-keys',
        name: 'vms.access.ssh_keys',
        middleware: ['auth:sanctum', 'active', 'throttle:vm-actions'],
    )]
    public function syncSshKeys(UpdateVmSshKeysRequest $request, VirtualMachine $virtualMachine): JsonResponse
    {
        Gate::authorize('executeAction', $virtualMachine);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();
        $rawIds = $validated['ssh_key_ids'] ?? [];
        /** @var list<int> $sshKeyIds */
        $sshKeyIds = is_array($rawIds)
            ? array_values(array_map(static fn (mixed $id): int => Cast::int($id), $rawIds))
            : [];

        $vm = $this->accessService->syncSshKeys($virtualMachine, $sshKeyIds);

        return response()->json([
            'message' => Cast::string(__('messages.vm.ssh_keys_updated')),
            'virtual_machine' => new VirtualMachineResource($vm),
        ], 200);
    }

    /**
     * Re-dispatch failed initial access provisioning for a running instance.
     */
    #[Post(
        'vms/{virtualMachine}/access/retry',
        name: 'vms.access.retry',
        middleware: ['auth:sanctum', 'active', 'throttle:vm-actions', 'idempotency:redact=generated_password'],
    )]
    public function retry(Request $request, VirtualMachine $virtualMachine): JsonResponse
    {
        Gate::authorize('executeAction', $virtualMachine);

        $vm = $this->accessService->retryProvisioning($virtualMachine);

        return response()->json([
            'message' => Cast::string(__('messages.vm.access_retry_dispatched')),
            'virtual_machine' => new VirtualMachineResource($vm),
        ], 202);
    }
}
