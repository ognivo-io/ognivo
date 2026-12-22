<?php

declare(strict_types=1);

namespace App\Services\TwoFactor;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use SensitiveParameter;

/**
 * Renders otpauth:// URIs to inline base64 SVG data URIs strictly on the server.
 *
 * Never calls any external QR service.
 */
final class TotpQrRenderer
{
    public function renderDataUri(#[SensitiveParameter] string $otpauthUri, int $size = 200): string
    {
        $renderer = new ImageRenderer(
            new RendererStyle($size),
            new SvgImageBackEnd,
        );
        $writer = new Writer($renderer);
        $svg = $writer->writeString($otpauthUri);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
