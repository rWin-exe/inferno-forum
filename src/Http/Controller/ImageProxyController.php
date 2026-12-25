<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Http\Controller;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Media\ImageProxy;
use Inferno\Media\ImageProxyException;
use Inferno\Media\ImageResponse;
use Inferno\Routing\Attribute\Get;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * Images from other sites, served by the board (see ImageProxy). Only
 * addresses that the board signed when it rendered a message are fetched.
 */
final class ImageProxyController extends Controller
{
    public function __construct(
        private readonly ImageProxy $proxy,
        private readonly Settings $settings,
    ) {
    }

    #[Get('/proxy/image', name: 'asset.image-proxy')]
    public function show(Request $request): Response
    {
        $url = $this->proxy->verify($request->string('u'), $request->string('s'));
        if ($url === null || $this->settings->string(Setting::ExternalImages) !== 'proxy') {
            throw new NotFoundException();
        }
        try {
            $image = $this->proxy->image($url, $request->ip());
        } catch (ImageProxyException $e) {
            return ImageResponse::failure($e);
        }
        return ImageResponse::of($image, $request) ?? throw new NotFoundException();
    }
}
