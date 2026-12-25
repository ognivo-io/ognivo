<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\Contracts;

use App\DTO\Host\HostResourcesDTO;
use App\DTO\Hypervisor\RawInstanceMetricsDTO;
use App\Exceptions\DriverUnavailableException;
use App\Models\Host;
use App\Models\StorageVolume;
use App\Models\VirtualMachine;
use App\ValueObjects\Hypervisor\ExecResult;
use App\ValueObjects\Hypervisor\GuestFile;
use App\ValueObjects\Hypervisor\InstanceProbeResult;
use App\ValueObjects\Hypervisor\InstanceResourceSpec;
use App\ValueObjects\Hypervisor\InstanceStorageLayout;
use App\ValueObjects\Hypervisor\OperationStatus;
use App\ValueObjects\Hypervisor\ResourceUpdateAssessment;
use App\ValueObjects\Hypervisor\ResourceUpdateResult;
use App\ValueObjects\Hypervisor\StoragePoolResources;

/**
 * Interface contract for hypervisor providers (Incus, Fake/Mock, Proxmox, etc.).
 */
interface HypervisorDriverInterface
{
    /**
     * Create an instance (VM or container) on the hypervisor host.
     *
     * @return bool True if creation was initiated or completed successfully.
     */
    public function createInstance(VirtualMachine $vm): bool;

    /**
     * Start the specified instance.
     *
     * @return bool True if startup succeeded.
     */
    public function startInstance(VirtualMachine $vm): bool;

    /**
     * Stop or shutdown the specified instance.
     *
     * @param  bool  $force  Whether to force immediate termination (SIGKILL).
     * @return bool True if shutdown succeeded.
     */
    public function stopInstance(VirtualMachine $vm, bool $force = false): bool;

    /**
     * Suspend (pause or freeze) the specified instance.
     *
     * @return bool True if suspend succeeded.
     */
    public function suspendInstance(VirtualMachine $vm): bool;

    /**
     * Delete the specified instance and release its storage.
     *
     * @return bool True if deletion succeeded.
     */
    public function deleteInstance(VirtualMachine $vm): bool;

    /**
     * Retrieve the current live status from the hypervisor.
     *
     * @return string Status string (e.g. 'Running', 'Stopped', 'Error').
     */
    public function getInstanceStatus(VirtualMachine $vm): string;

    /**
     * Perform a read-only existence and status probe for a named instance in a project.
     *
     * Strictly distinguishes a verified Incus/LXD JSON 404 from unreachable hosts
     * and non-404 HTTP or proxy errors.
     */
    public function probeInstance(string $project, string $name): InstanceProbeResult;

    /**
     * Retrieve full live instance state including network device addresses.
     *
     * @return array<string, mixed>
     */
    public function getInstanceState(VirtualMachine $vm): array;

    /**
     * Retrieve the raw boot/console log buffer from the hypervisor.
     */
    public function getInstanceConsoleLog(VirtualMachine $vm): string;

    /**
     * List projects on the hypervisor host.
     *
     * @return list<string>
     */
    public function listProjects(): array;

    /**
     * List all instances on the hypervisor for a given project (or all projects).
     *
     * @return list<array{name: string, project: string, status: string}>
     */
    public function listInstances(?string $project = null): array;

    /**
     * Delete the specified project on the hypervisor host.
     *
     * @return bool True if deletion succeeded or project does not exist.
     */
    public function deleteProject(string $project): bool;

    /**
     * Create a snapshot for the specified instance.
     *
     * @return bool True if snapshot creation succeeded.
     */
    public function createSnapshot(VirtualMachine $vm, string $name): bool;

    /**
     * List all snapshots for the specified instance.
     *
     * @return list<array{name: string, created_at: string, size: int|null}>
     */
    public function listSnapshots(VirtualMachine $vm): array;

    /**
     * Restore the specified instance to a named snapshot.
     *
     * @return bool True if snapshot restoration succeeded.
     */
    public function restoreSnapshot(VirtualMachine $vm, string $name): bool;

    /**
     * Delete a named snapshot from the specified instance.
     *
     * @return bool True if snapshot deletion succeeded.
     */
    public function deleteSnapshot(VirtualMachine $vm, string $name): bool;

    /**
     * Create an interactive console session operation on the hypervisor.
     *
     * @param  string  $type  Console type ('console' for text/serial, 'vga' for graphical display).
     * @return array{operation_id: string, websocket_path: string, control_path: string|null, type: string, driver?: string}
     */
    public function createConsoleSession(VirtualMachine $vm, string $type = 'console', int $width = 80, int $height = 24): array;

    /**
     * Create an interactive exec shell session operation on the hypervisor.
     *
     * @return array{operation_id: string, websocket_path: string, control_path: string|null, type: string, driver: string}
     */
    public function createExecSession(VirtualMachine $vm, int $width = 80, int $height = 24): array;

    /**
     * Cancel/delete a running or waiting operation on the hypervisor.
     */
    public function cancelOperation(VirtualMachine $vm, string $operationId): bool;

    /**
     * Retrieve discovered compute and storage resources for the host.
     */
    public function getHostResources(Host $host): HostResourcesDTO;

    /**
     * Retrieve raw OpenMetrics telemetry for all running instances on the specified host.
     *
     * @return array<string, RawInstanceMetricsDTO> Keyed by "{project}/{name}"
     */
    public function getHostInstanceMetrics(Host $host, int $timeoutSeconds = 10): array;

    /**
     * Retrieve the current observed resource specification of an instance from the hypervisor.
     *
     * @throws DriverUnavailableException When the hypervisor host is unreachable or fails to respond.
     */
    public function getInstanceResourceSpec(VirtualMachine $vm): InstanceResourceSpec;

    /**
     * Retrieve the live root pool, root size, and attached custom disk volumes of an instance.
     *
     * @throws DriverUnavailableException When the hypervisor host is unreachable or fails to respond.
     */
    public function getInstanceStorageLayout(VirtualMachine $vm): InstanceStorageLayout;

    /**
     * Assess whether a target resource specification can be applied online, requires stop, or is unsupported.
     */
    public function assessResourceUpdate(VirtualMachine $vm, InstanceResourceSpec $target): ResourceUpdateAssessment;

    /**
     * Apply a target resource specification update to the instance on the hypervisor.
     */
    public function applyResourceUpdate(VirtualMachine $vm, InstanceResourceSpec $target): ResourceUpdateResult;

    /**
     * Query the status of an asynchronous hypervisor operation.
     */
    public function getOperationStatus(VirtualMachine $vm, string $operationId): OperationStatus;

    /**
     * Execute a non-interactive command inside the specified instance.
     *
     * @param  list<string>  $command
     */
    public function execInstance(VirtualMachine $vm, array $command, int $timeoutSeconds = 30): ExecResult;

    /**
     * Read a file from the guest instance filesystem, or return null if not found.
     */
    public function readFile(VirtualMachine $vm, string $path): ?GuestFile;

    /**
     * Write a file to the guest instance filesystem, overwriting if it already exists.
     */
    public function writeFile(VirtualMachine $vm, string $path, string $content, int $uid = 0, int $gid = 0, string $mode = '0600'): void;

    /**
     * Ensure a directory exists on the guest instance filesystem.
     */
    public function ensureDirectory(VirtualMachine $vm, string $path, int $uid = 0, int $gid = 0, string $mode = '0700'): void;

    /**
     * Determine whether the instance is running and its guest agent is ready to accept exec and file calls.
     */
    public function isAgentReady(VirtualMachine $vm): bool;

    /**
     * Fetch live physical space resources for a single storage pool.
     */
    public function getPoolResources(Host $host, string $poolName): StoragePoolResources;

    /**
     * List custom storage volumes inside a tenant project on a storage pool.
     *
     * @return list<array{name: string, content_type: string, config: array<string, mixed>, used_by: list<string>}>
     */
    public function listCustomVolumes(Host $host, string $poolName, string $project): array;

    /**
     * Create a custom storage volume in the tenant project.
     */
    public function createCustomVolume(StorageVolume $volume, string $poolName): bool;

    /**
     * Scale up a custom storage volume to the target size in GiB.
     */
    public function resizeCustomVolume(StorageVolume $volume, string $poolName, int $targetSizeGb): bool;

    /**
     * Delete a detached custom storage volume. Returns true on confirmed deletion or verified 404.
     */
    public function deleteCustomVolume(StorageVolume $volume, string $poolName): bool;

    /**
     * Attach a custom storage volume to an instance via GET + PUT + If-Match.
     */
    public function attachCustomVolume(
        VirtualMachine $vm,
        StorageVolume $volume,
        string $poolName,
        string $deviceName,
        ?string $mountPath,
        bool $readonly,
    ): bool;

    /**
     * Detach a custom storage volume device from an instance via GET + PUT + If-Match.
     */
    public function detachCustomVolume(VirtualMachine $vm, string $deviceName): bool;

    /**
     * Reconcile desired custom volume devices and optional root.size via GET + PUT + If-Match.
     *
     * @param  array<string, array<string, string>>  $desiredVolumeDevices
     */
    public function reconcileInstanceStorageDevices(
        VirtualMachine $vm,
        array $desiredVolumeDevices,
        ?int $rootSizeGb = null,
    ): bool;
}
