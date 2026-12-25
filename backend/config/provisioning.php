<?php

declare(strict_types=1);

return [
    'network_wait_seconds' => (int) env('PROVISION_NETWORK_WAIT_SECONDS', 120),
    'poll_interval_seconds' => (int) env('PROVISION_POLL_INTERVAL_SECONDS', 10),
    'job_deadline_seconds' => (int) env('PROVISION_JOB_DEADLINE_SECONDS', 900),

    /*
    |--------------------------------------------------------------------------
    | Host Capacity Reserves
    |--------------------------------------------------------------------------
    |
    | Absolute capacity reserved for host OS / overhead before provisioning.
    | Formula: committed + requested <= total * overcommit - reserve
    |
    */
    'host_cpu_reserve_cores' => (int) env('PROVISION_HOST_CPU_RESERVE_CORES', 0),
    'host_ram_reserve_mb' => (int) env('PROVISION_HOST_RAM_RESERVE_MB', 1024),
    'host_disk_reserve_gb' => (int) env('PROVISION_HOST_DISK_RESERVE_GB', 0),

    /*
    |--------------------------------------------------------------------------
    | Default Storage Pool
    |--------------------------------------------------------------------------
    |
    | Default Incus/LXD storage pool for provisioning instances and calculating
    | host disk capacity.
    |
    */
    'storage_pool' => env('PROVISION_STORAGE_POOL', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Ephemeral Guest Access Material
    |--------------------------------------------------------------------------
    |
    | TTL and sweep intervals for ephemeral hashed guest passwords stored in
    | access_provisions during provisioning and credential resets.
    |
    */
    'access_material_ttl_minutes' => (int) env('ACCESS_MATERIAL_TTL_MINUTES', 30),
    'access_provision_sweep_seconds' => (int) env('ACCESS_PROVISION_SWEEP_SECONDS', 120),
    'access_lock_ttl_seconds' => (int) env('ACCESS_LOCK_TTL_SECONDS', 660),
    'ssh_install_budget_seconds' => (int) env('SSH_INSTALL_BUDGET_SECONDS', 240),
    'password_hash_rounds' => (int) env('PASSWORD_HASH_ROUNDS', 100000),

    /*
    |--------------------------------------------------------------------------
    | VM Operation Lease TTL
    |--------------------------------------------------------------------------
    |
    | Default TTL (seconds) for the Redis-backed VmOperationLease guarding
    | hypervisor mutations on an instance or volume. Must comfortably exceed
    | the 120s hypervisor operation wait so leases are never stolen mid-flight.
    |
    */
    'vm_operation_lease_ttl_seconds' => (int) env('PROVISION_VM_OPERATION_LEASE_TTL_SECONDS', 300),
];
