FFmpeg for Venusian Topside: a media decoder. Joined to a sound output by topside, it plays a file or an address and hands a video's pictures over for any painter to draw.

## Requirements

- PHP 8.4.27+ or 8.5.12+, on Linux or macOS
- ext-ffmpeg 0.11.0 or newer, and FFmpeg 7.1 or newer
- ext-posi, for the memory pictures are decoded into
- a package that adds a sound output, such as `jovian/topside-libsoundio`

## Install

```bash
composer require jovian/topside-ffmpeg jovian/topside-libsoundio
```

Name both in `config/media.php`, or in the environment. They are used when no player is named:

```
MEDIA_DECODER=ffmpeg
MEDIA_OUTPUT=libsoundio
```

## Use

```php
$this->player = Media::player();
$this->player->open(storage_path('media/launch.mp4'));
$this->player->play();

// where the application paints
$this->picture = $this->player->frame() ?? $this->picture;

if ($this->picture) {
    $buffer->drawImage($this->picture, $from, $onto);
}
```

- It decodes whatever the installed FFmpeg decodes.
- It runs on a thread of its own on a thread-safe PHP with ext-parallel, and on the loop otherwise.
- Moving to a time goes to the exact picture, so it decodes from the key frame before it.
- Colors are converted as standard definition video's are. High definition video is a little off: a red made as 200, 50, 50 is shown as 184, 33, 50.
- A video that is to be turned or stretched as it is shown, as some phones record, is shown as it is stored.

## License

MIT. See [LICENSE](LICENSE).
