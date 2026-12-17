<?php

namespace Jovian\Media\FFmpeg\Media;

use AVFormatContext;
use SwrContext;
use SwsContext;
use AVChannelLayout;
use Surface\Contracts\Media\MediaInfo;
use Surface\Contracts\Media\SoundFormat;
use Surface\Contracts\Media\DecodesMedia;
use Surface\Contracts\Drawing\PixelMemory;

/**
 * Decodes with FFmpeg: libavformat reads the source, libavcodec decodes it, libswscale makes each
 * picture 32 bits a pixel and libswresample makes the sound what the output takes.
 */
class FFmpegDecoder implements DecodesMedia
{
    private ?AVFormatContext $source = null;

    private ?DecodedStream $pictures = null;

    private ?DecodedStream $sounds = null;

    private ?SwsContext $scaler = null;

    private ?SwrContext $resampler = null;

    /** @var list<int>|null the sample format, rate and channels the resampler takes */
    private ?array $resampled = null;

    private ?SoundFormat $sound = null;

    private ?MediaInfo $info = null;

    private ?string $error = null;

    /** Where the source's own times begin, in seconds. */
    private float $start = 0.0;

    /** Whether the source was read to its end. */
    private bool $read = false;

    private float $picture_time = 0.0;

    private float $sound_time = 0.0;

    /** Whether the piece of sound it holds is still to be given to the resampler. */
    private bool $fresh = false;

    public function leavesThread(): bool
    {
        return true;
    }

    public function open(string $source, ?SoundFormat $sound): ?MediaInfo
    {
        $this->close();
        $this->error = null;
        $this->sound = $sound;

        // What goes wrong is answered by error(), so FFmpeg has nothing to print.
        av_log_set_level(AV_LOG_QUIET);

        $options = null;
        $result = avformat_open_input($this->source, $source, null, $options);

        if ($result >= 0) {
            $result = avformat_find_stream_info($this->source, null);
        }

        if ($result < 0) {
            $this->error = $this->describe($result);
            $this->close();
        } else {
            $this->pictures = DecodedStream::best($this->source, AVMEDIA_TYPE_VIDEO);
            $this->sounds = $sound ? DecodedStream::best($this->source, AVMEDIA_TYPE_AUDIO) : null;

            $start = $this->source->start_time();
            $this->start = ($start === AV_NOPTS_VALUE) ? 0.0 : $start / AV_TIME_BASE;
            $duration = $this->source->duration();

            $this->info = new MediaInfo(
                ($duration > 0) ? $duration / AV_TIME_BASE : null,
                $this->pictures?->codec->width(),
                $this->pictures?->codec->height(),
                !is_null($this->sounds),
            );
        }

        return $this->info;
    }

    public function nextPicture(): bool
    {
        $results = $this->pictures && $this->next($this->pictures);

        if ($results) {
            $this->picture_time = $this->pictures->time($this->start) ?? $this->picture_time + $this->pictures->interval();
        }

        return $results;
    }

    public function pictureTime(): float
    {
        return $this->picture_time;
    }

    public function writePicture(PixelMemory $into): bool
    {
        $frame = $this->pictures->frame;

        // A source may change its size or its format as it goes; what it is written as stays the same.
        $this->scaler = sws_getCachedContext(
            $this->scaler,
            $frame->width(),
            $frame->height(),
            $frame->format(),
            $this->info->width,
            $this->info->height,
            AV_PIX_FMT_BGRA,
            SWS_BILINEAR,
            null,
            null,
            null,
        );

        return $this->scaler && sws_scale(
            $this->scaler,
            $frame->data(),
            $frame->linesize(),
            0,
            $frame->height(),
            [$into->address],
            [$into->pitch],
        ) > 0;
    }

    public function nextSound(): bool
    {
        do {
            $results = $this->sounds && $this->next($this->sounds);
        } while ($results && !$this->readyResampler());

        if ($results) {
            $this->sound_time = $this->sounds->time($this->start) ?? $this->sound_time;
            $this->fresh = true;
        }

        return $results;
    }

    public function soundTime(): float
    {
        return $this->sound_time;
    }

    public function writeSound(int $address, int $room, bool $silent): int
    {
        // What does not fit stays in the resampler, and is taken from there with nothing new to give.
        $frame = $this->sounds->frame;
        $wrote = swr_convert(
            $this->resampler,
            [$address],
            $room,
            $this->fresh ? $frame->data() : null,
            $this->fresh ? $frame->nb_samples() : 0,
        );

        $this->fresh = false;
        $wrote = max(0, $wrote);

        if ($silent && ($wrote > 0)) {
            av_samples_set_silence([$address], 0, $wrote, $this->sound->channels, AV_SAMPLE_FMT_FLT);
        }

        $this->sound_time += $wrote / $this->sound->rate;

        return $wrote;
    }

    public function seek(float $seconds): bool
    {
        $at = (int) round(($seconds + $this->start) * AV_TIME_BASE);
        $results = avformat_seek_file($this->source, -1, PHP_INT_MIN, $at, $at, 0) >= 0;

        if ($results) {
            $this->pictures?->flush();
            $this->sounds?->flush();
            $this->read = false;
            $this->freeResampler();
        }

        return $results;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function close(): void
    {
        $this->pictures?->free();
        $this->sounds?->free();
        $this->pictures = $this->sounds = null;
        $this->freeResampler();

        if ($this->scaler) {
            sws_freeContext($this->scaler);
            $this->scaler = null;
        }

        if ($this->source) {
            avformat_close_input($this->source);
        }

        $this->source = null;
        $this->info = null;
        $this->read = false;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Decodes a stream's next frame, reading as much of the source as that takes.
     */
    private function next(DecodedStream $stream): bool
    {
        while (($results = $stream->receive()) === null) {
            $stream->send($this->packetsFor($stream));
        }

        return $results;
    }

    /**
     * Reads until the stream has a packet. Those of the other stream are kept until it is asked for.
     *
     * @return bool false when the source has no more for it
     */
    private function packetsFor(DecodedStream $stream): bool
    {
        while (!$stream->hasPackets() && !$this->read) {
            $packet = av_packet_alloc();
            $result = av_read_frame($this->source, $packet);

            if ($result >= 0) {
                foreach ([$this->pictures, $this->sounds] as $kept) {
                    if ($kept?->index === $packet->stream_index()) {
                        $kept->keep($packet);
                        $packet = null;
                        break;
                    }
                }
            } else {
                $this->read = true;

                // A source that breaks off is played as far as it goes; one that cannot be reached is not.
                if (($result !== AVERROR_EOF) && ($result !== AVERROR_INVALIDDATA)) {
                    $this->error = $this->describe($result);
                }
            }

            if ($packet) {
                av_packet_free($packet);
            }
        }

        return $stream->hasPackets();
    }

    /**
     * Readies the resampler for the sound it holds, which may change its form as it goes.
     */
    private function readyResampler(): bool
    {
        $frame = $this->sounds->frame;
        $layout = $frame->ch_layout();
        $form = [$frame->format(), $frame->sample_rate(), $layout->nb_channels];

        if ($form !== $this->resampled) {
            $this->freeResampler();

            // Some sources say how many channels there are and not which.
            if ($layout->order === 0) {
                av_channel_layout_default($layout, $layout->nb_channels);
            }

            $into = new AVChannelLayout();
            av_channel_layout_default($into, $this->sound->channels);
            $made = swr_alloc_set_opts2(
                $this->resampler,
                $into,
                AV_SAMPLE_FMT_FLT,
                $this->sound->rate,
                $layout,
                $form[0],
                $form[1],
                0,
                0,
            );

            if (($made >= 0) && (swr_init($this->resampler) >= 0)) {
                $this->resampled = $form;
            } else {
                $this->freeResampler();
            }
        }

        return !is_null($this->resampler);
    }

    private function freeResampler(): void
    {
        if ($this->resampler) {
            swr_free($this->resampler);
        }

        $this->resampler = null;
        $this->resampled = null;
        $this->fresh = false;
    }

    private function describe(int $error): string
    {
        $text = '';
        av_strerror($error, $text, 256);

        return $text.'.';
    }
}
