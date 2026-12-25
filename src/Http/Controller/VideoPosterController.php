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
use Inferno\Media\VideoPosters;
use Inferno\Routing\Attribute\Get;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * The preview frame of a video in a message (see VideoPosters), served like
 * any image from another site through the image proxy. Only addresses that
 * the board signed when it showed a message are served.
 */
final class VideoPosterController extends Controller
{
    public function __construct(
        private readonly VideoPosters $posters,
        private readonly ImageProxy $proxy,
        private readonly Settings $settings,
    ) {
    }

    #[Get('/media/posters/{provider:alpha}/{id:token}', name: 'asset.video-poster')]
    public function show(Request $request, string $provider, string $id): Response
    {
        $video = $this->settings->string(Setting::ExternalImages) === 'proxy' ? $this->posters->verified($provider, $id, $request->string('s')) : null;
        if ($video === null) {
            throw new NotFoundException();
        }
        try {
            $source = $this->posters->source($provider, $video, $request->ip());
            if ($source === null) {
                throw new ImageProxyException('The video site names no preview frame.', 404);
            }
            $image = $this->proxy->image($source, $request->ip());
        } catch (ImageProxyException $e) {
            return ImageResponse::failure($e);
        }
        return ImageResponse::of($image, $request) ?? throw new NotFoundException();
    }
}
