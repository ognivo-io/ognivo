<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Host\AddHostWithCertificateAction;
use App\Actions\Host\ConnectHostWithTokenAction;
use App\Actions\Host\CreateHostAction;
use App\Actions\Host\VerifyDraftHostConnectionAction;
use App\DTO\Host\HostFilterDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddHostCertificateRequest;
use App\Http\Requests\Admin\ConnectHostTokenRequest;
use App\Http\Requests\Admin\CreateHostRequest;
use App\Http\Requests\Admin\PreviewHostImageDetachRequest;
use App\Http\Requests\Admin\RetrustHostRequest;
use App\Http\Requests\Admin\UpdateHostRequest;
use App\Http\Requests\Admin\VerifyHostConnectionRequest;
use App\Http\Resources\HostNodeResource;
use App\Http\Resources\TenantHostResource;
use App\Models\Host;
use App\Models\User;
use App\Queries\Host\ListActiveHostsQuery;
use App\Queries\Host\PaginateAdminHostsQuery;
use App\Services\HostNodeService;
use App\Services\Hypervisor\TenantProjectProvisioner;
use App\Services\ImageAttachmentService;
use App\Services\IncusConnectionChecker;
use App\Services\IncusTrustService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Put;
use Throwable;

/**
 * Controller managing Incus / LXD host nodes and multi-region hypervisor clusters.
 */
final class HostNodeController extends Controller
{
    public function __construct(
        private readonly HostNodeService $hostNodeService,
        private readonly IncusTrustService $trustService,
        private readonly IncusConnectionChecker $connectionChecker,
        private readonly ImageAttachmentService $imageAttachmentService,
        private readonly ListActiveHostsQuery $listActiveHostsQuery,
        private readonly PaginateAdminHostsQuery $paginateAdminHostsQuery,
        private readonly CreateHostAction $createHostAction,
        private readonly ConnectHostWithTokenAction $connectHostWithTokenAction,
        private readonly AddHostWithCertificateAction $addHostWithCertificateAction,
        private readonly VerifyDraftHostConnectionAction $verifyDraftConnectionAction,
    ) {}

    /**
     * List active host nodes for user provisioning.
     * (Accessible by all authenticated users)
     */
    #[Get('hosts', name: 'hosts.active', middleware: ['auth:sanctum', 'active'])]
    public function listActive(Request $request): JsonResponse
    {
        $hosts = $this->listActiveHostsQuery->handle();

        /** @var User|null $user */
        $user = $request->user();
        $isAdmin = $user !== null && $user->hasRole('admin');

        $resource = $isAdmin
            ? HostNodeResource::collection($hosts)
            : TenantHostResource::collection($hosts);

        return response()->json([
            'data' => $resource,
        ]);
    }

    /**
     * List all host nodes with infrastructure stats for admins.
     */
    #[Get('admin/hosts', name: 'admin.hosts.index', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function index(Request $request): JsonResponse
    {
        $paginator = $this->paginateAdminHostsQuery->handle(HostFilterDTO::fromRequest($request));

        return response()->json([
            'data' => HostNodeResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }

    /**
     * Create a new host node (supports token onboarding, certificate pinning, or direct).
     */
    #[Post('admin/hosts', name: 'admin.hosts.store', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function store(CreateHostRequest $request): JsonResponse
    {
        $host = $this->createHostAction->handle($request->toOnboardingDTO());

        return response()->json([
            'message' => 'Compute node created successfully.',
            'host' => new HostNodeResource($host),
        ], 201);
    }

    /**
     * Connect host using single-use trust token (Part 1 primary action).
     */
    #[Post('admin/hosts/connect-token', name: 'admin.hosts.connect_token', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function connectWithToken(ConnectHostTokenRequest $request): JsonResponse
    {
        $host = $this->connectHostWithTokenAction->handle($request->toDTO());

        return response()->json([
            'message' => 'Compute node onboarded and trusted successfully via token.',
            'host' => new HostNodeResource($host),
        ], 201);
    }

    /**
     * Add host with pre-trusted certificate (Part 1 secondary action).
     */
    #[Post('admin/hosts/add-certificate', name: 'admin.hosts.add_certificate', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function addWithCertificate(AddHostCertificateRequest $request): JsonResponse
    {
        $host = $this->addHostWithCertificateAction->handle($request->toDTO());

        return response()->json([
            'message' => 'Compute node verified and added successfully.',
            'host' => new HostNodeResource($host),
        ], 201);
    }

    /**
     * Update an existing host node.
     */
    #[Put('admin/hosts/{host}', name: 'admin.hosts.update', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function update(UpdateHostRequest $request, Host $host): JsonResponse
    {
        $updatedHost = $this->hostNodeService->update($host, $request->toDTO());

        return response()->json([
            'message' => 'Compute node updated successfully.',
            'host' => new HostNodeResource($updatedHost),
        ]);
    }

    /**
     * Preview impact of detaching images from an existing host node.
     */
    #[Post('admin/hosts/{host}/images/preview-detach', name: 'admin.hosts.images.preview_detach', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function previewImageDetach(PreviewHostImageDetachRequest $request, Host $host): JsonResponse
    {
        $preview = $this->imageAttachmentService->preview($host, $request->toImageSelection());

        return response()->json($preview);
    }

    /**
     * Delete a host node.
     */
    #[Delete('admin/hosts/{host}', name: 'admin.hosts.destroy', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function destroy(Host $host): JsonResponse
    {
        $this->hostNodeService->delete($host);

        return response()->json([
            'message' => 'Compute node deleted successfully.',
        ]);
    }

    /**
     * Verify connection to a compute node before saving or with dynamic credentials.
     */
    #[Post('admin/hosts/verify-connection', name: 'admin.hosts.verify_connection_dynamic', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function verifyDraftConnection(VerifyHostConnectionRequest $request): JsonResponse
    {
        $result = $this->verifyDraftConnectionAction->handle($request->toDTO());

        return response()->json($result->toArray());
    }

    /**
     * Re-trust an existing compute node using a new trust token.
     */
    #[Post('admin/hosts/{host}/retrust', name: 'admin.hosts.retrust', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function retrust(RetrustHostRequest $request, Host $host): JsonResponse
    {
        $host = $this->trustService->retrustHostWithToken($host, $request->token());

        return response()->json([
            'message' => 'Compute node re-trusted successfully.',
            'host' => new HostNodeResource($host),
        ]);
    }

    /**
     * Verify connection and cryptographic trust to an existing saved compute node.
     */
    #[Post('admin/hosts/{host}/verify-connection', name: 'admin.hosts.verify_connection', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function verifyConnection(Host $host): JsonResponse
    {
        $result = $this->connectionChecker->check($host);

        return response()->json($result->toArray());
    }

    /**
     * Discover real network interfaces and storage pools on a compute node.
     */
    #[Get('admin/hosts/{host}/resources', name: 'admin.hosts.resources', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function discoverResources(Host $host, TenantProjectProvisioner $provisioner): JsonResponse
    {
        return response()->json($provisioner->discoverHostResources($host));
    }

    /**
     * Synchronize live compute and storage capacity from the hypervisor.
     */
    #[Post('admin/hosts/{host}/sync-resources', name: 'admin.hosts.sync_resources', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function syncResources(Request $request, Host $host): JsonResponse
    {
        try {
            $result = $this->hostNodeService->syncHostResourcesWithCount(
                $host,
                force: $request->boolean('reset_manual_capacity', false),
            );

            return response()->json([
                'message' => 'Compute node capacity synchronized successfully from hypervisor.',
                'newly_discovered_pools_count' => $result['newly_discovered_pools_count'],
                'host' => new HostNodeResource($result['host']),
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'message' => 'Failed to synchronize compute node capacity: '.$e->getMessage(),
            ], 502);
        }
    }
}
