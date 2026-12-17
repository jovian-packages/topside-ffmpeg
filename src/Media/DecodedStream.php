<?php

namespace Jovian\Media\FFmpeg\Media;

use AVFrame;
use AVPacket;
use AVStream;
use AVCodecContext;
use AVFormatContext;

/**
 * One stream of a source: its decoder, the frame it decoded last, and its packets that were read and
 * not decoded yet.
 */
class DecodedStream
{
    /** @var list<AVPacket> */
    private array $packets = [];

    /** Whether the decoder was told that nothing more comes. */
    private bool $ending = false;

    private readonly float $time_base;

    private function __construct(
        public readonly int $index,
        private readonly AVStream $stream,
        public ?AVCodecContext $codec,
        public ?AVFrame $frame,
    ) {
        $base = $stream->time_base();
        $this->time_base = $base->num / $base->den;
    }

    /**
     * The stream of a kind that FFmpeg would play; null when there is none it can decode.
     *
     * @param int $kind an AVMEDIA_TYPE_*
     */
    public static function best(AVFormatContext $source, int $kind): ?self
    {
        $results = null;
        $decoder = null;
        $index = av_find_best_stream($source, $kind, -1, -1, $decoder, 0);

        if (($index >= 0) && $decoder) {
            $stream = $source->streams()[$index];
            $codec = avcodec_alloc_context3($decoder);

            // As many threads as the machine suits, which the command line tools ask for too.
            $options = null;
            av_dict_set($options, 'threads', 'auto', 0);

            $opened = (avcodec_parameters_to_context($codec, $stream->codecpar()) >= 0)
                && (avcodec_open2($codec, $decoder, $options) >= 0);

            if ($options) {
                av_dict_free($options);
            }

            if ($opened) {
                $results = new self($index, $stream, $codec, av_frame_alloc());
            } else {
                avcodec_free_context($codec);
            }
        }

        return $results;
    }

    /**
     * Takes the next decoded frame.
     *
     * @return bool|null null when the decoder is to be sent more first; false at the end
     */
    public function receive(): ?bool
    {
        $result = avcodec_receive_frame($this->codec, $this->frame);

        return match (true) {
            $result >= 0 => true,
            $this->ending || ($result === AVERROR_EOF) => false,
            default => null,
        };
    }

    /**
     * Sends the decoder the next packet kept, or the end. A packet it cannot read is passed over.
     */
    public function send(bool $more): void
    {
        $packet = $more ? array_shift($this->packets) : null;
        avcodec_send_packet($this->codec, $packet);
        $this->ending = !$more;

        if ($packet) {
            av_packet_free($packet);
        }
    }

    public function keep(AVPacket $packet): void
    {
        $this->packets[] = $packet;
    }

    public function hasPackets(): bool
    {
        return $this->packets !== [];
    }

    /**
     * The frame's time in seconds from a start; null when the source does not say.
     */
    public function time(float $start): ?float
    {
        $time = $this->frame->best_effort_timestamp();

        return ($time === AV_NOPTS_VALUE) ? null : $time * $this->time_base - $start;
    }

    /**
     * The seconds from one frame to the next.
     */
    public function interval(): float
    {
        $rate = $this->stream->avg_frame_rate();

        return ($rate->num > 0) ? $rate->den / $rate->num : 0.0;
    }

    /**
     * Drops what was read and decoded, after the source was moved.
     */
    public function flush(): void
    {
        $this->dropPackets();
        avcodec_flush_buffers($this->codec);
        $this->ending = false;
    }

    public function free(): void
    {
        $this->dropPackets();
        av_frame_free($this->frame);
        avcodec_free_context($this->codec);
    }

    private function dropPackets(): void
    {
        foreach ($this->packets as $packet) {
            av_packet_free($packet);
        }

        $this->packets = [];
    }
}
