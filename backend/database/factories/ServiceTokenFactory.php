<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Auth\TokenAbility;
use App\Models\ServiceToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceToken>
 */
class ServiceTokenFactory extends Factory
{
    protected $model = ServiceToken::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $secret = bin2hex(random_bytes(20));

        return [
            'name' => mb_substr($this->faker->unique()->words(2, true), 0, 100),
            'token_prefix' => ServiceToken::TOKEN_PREFIX.substr($secret, 0, 8),
            'description' => null,
            'token_hash' => hash('sha256', $secret),
            'abilities' => TokenAbility::values(),
            'rate_limit_per_minute' => 60,
            'last_used_at' => null,
            'expires_at' => null,
            'revoked_at' => null,
            'created_by_user_id' => null,
            'revoked_by_user_id' => null,
        ];
    }

    /**
     * Set specific abilities on the generated service token.
     *
     * @param  list<string>  $abilities
     */
    public function withAbilities(array $abilities): static
    {
        return $this->state(fn (): array => [
            'abilities' => $abilities,
        ]);
    }

    /**
     * Indicate that the service token is expired.
     */
    public function expired(): static
    {
        return $this->state(fn (): array => [
            'expires_at' => now()->subDay(),
        ]);
    }

    /**
     * Indicate that the service token has been revoked.
     */
    public function revoked(?User $revokedBy = null): static
    {
        return $this->state(fn (): array => [
            'revoked_at' => now()->subHour(),
            'revoked_by_user_id' => $revokedBy?->id,
        ]);
    }
}
