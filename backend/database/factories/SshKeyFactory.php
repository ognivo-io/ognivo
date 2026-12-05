<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SshKey;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SshKey>
 */
final class SshKeyFactory extends Factory
{
    protected $model = SshKey::class;

    /**
     * Define the model's default state.
     *
     * @return array<model-property<SshKey>, mixed>
     */
    public function definition(): array
    {
        $keyType = 'ssh-ed25519';
        $rawPublicKey = random_bytes(32);
        $wireBlob = pack('Na*Na*', strlen($keyType), $keyType, strlen($rawPublicKey), $rawPublicKey);
        $encodedKey = base64_encode($wireBlob);
        $fingerprint = 'SHA256:'.rtrim(base64_encode(hash('sha256', $wireBlob, true)), '=');

        return [
            'user_id' => User::factory(),
            'name' => 'key-'.$this->faker->unique()->lexify('??????'),
            'public_key' => sprintf('%s %s test@ognivo.local', $keyType, $encodedKey),
            'fingerprint' => $fingerprint,
        ];
    }
}
