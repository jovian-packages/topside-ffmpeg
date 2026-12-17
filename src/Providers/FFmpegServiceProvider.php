<?php

namespace Jovian\Media\FFmpeg\Providers;

use Surface\Media\MediaDecoderManager;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\Media\FFmpeg\Media\FFmpegDecoder;

class FFmpegServiceProvider extends ServiceProvider
{
    /**
     * Adds this library's decoder to topside's manager, for config.media.decoder to name.
     */
    public function register(): void
    {
        $this->callAfterResolving(
            MediaDecoderManager::class,
            fn(MediaDecoderManager $decoders) => $decoders->extend('ffmpeg', fn() => new FFmpegDecoder()),
        );
    }
}
