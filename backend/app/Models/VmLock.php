<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SuspensionSource;
use App\Enums\Vm\VmLockScope;
use App\Enums\Vm\VmSuspensionReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * Independent policy lock attached to a virtual machine for a specific scope (admin, external, or account).
 *
 * @property int $id
 * @property int $virtual_machine_id
 * @property VmLockScope $scope
 * @property VmSuspensionReason $reason
 * @property string|null $note
 * @property int|null $created_by_id
 * @property SuspensionSource $created_by_source
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read VirtualMachine $virtualMachine
 * @property-read User|null $createdBy
 */
final class VmLock extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'virtual_machine_id',
        'scope',
        'reason',
        'note',
        'created_by_id',
        'created_by_source',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'virtual_machine_id' => 'integer',
            'scope' => VmLockScope::class,
            'reason' => VmSuspensionReason::class,
            'note' => 'string',
            'created_by_id' => 'integer',
            'created_by_source' => SuspensionSource::class,
        ];
    }

    /**
     * @return BelongsTo<VirtualMachine, $this>
     */
    public function virtualMachine(): BelongsTo
    {
        return $this->belongsTo(VirtualMachine::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
