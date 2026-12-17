<?php

use Surface\Contracts\Media\SoundFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Jovian\Media\FFmpeg\Media\FFmpegDecoder;

/*
 * The clip is one second: red for the first half and blue for the second, with a tone. The decoder is
 * asked what topside's joined player asks it. It has no speaker, so nothing is heard.
 */

beforeEach(function () {
    test()->clip = dirname(__DIR__).'/Fixtures/red-then-blue.mp4';
    test()->picture = posi_mem_alloc(64 * 48 * 4);
    test()->sound = posi_mem_alloc(12_000 * 8);
    test()->decoder = new FFmpegDecoder();
});

afterEach(function () {
    test()->decoder->close();
    posi_mem_free(test()->picture);
    posi_mem_free(test()->sound);
});

/**
 * Writes the picture the decoder holds and answers its middle pixel, by name. Video is lossy, so a
 * channel may be a step or two off.
 */
function heldColor(): string
{
    expect(test()->decoder->writePicture(new PixelMemory(test()->picture, 64 * 4)))->toBeTrue();

    [$blue, $green, $red, $alpha] = array_map(
        fn (int $channel): string => match (true) { $channel > 250 => '1', $channel < 5 => '0', default => '?' },
        array_values(unpack('C4', posi_mem_read(test()->picture, 4, 24 * 64 * 4 + 32 * 4))),
    );

    return match ($red.$green.$blue.$alpha) {
        '1001' => 'red',
        '0011' => 'blue',
        default => "red {$red}, green {$green}, blue {$blue}, alpha {$alpha}",
    };
}

it('decodes a video to its end, every picture in its color and all of its sound', function () {
    $info = test()->decoder->open(test()->clip, new SoundFormat(48_000, 2));

    expect([$info->width, $info->height, $info->sound])->toBe([64, 48, true])
        ->and($info->duration)->toEqualWithDelta(1.0, 0.05);

    // All of the pictures first: the sound between them is kept until it is asked for.
    for ($pictures = 0; test()->decoder->nextPicture(); $pictures++) {
        expect(heldColor())->toBe(test()->decoder->pictureTime() < 0.49 ? 'red' : 'blue');
    }

    for ($frames = 0, $loudest = 0.0; test()->decoder->nextSound();) {
        expect(test()->decoder->soundTime())->toEqualWithDelta($frames / 48_000, 0.03);

        do {
            $wrote = test()->decoder->writeSound(test()->sound, 500, false);
            $frames += $wrote;
            $samples = ($wrote > 0) ? unpack('g*', posi_mem_read(test()->sound, $wrote * 8, 0)) : [0.0];
            $loudest = max($loudest, ...$samples);
        } while ($wrote === 500);
    }

    expect($pictures)->toBe(30)
        ->and($frames)->toBeBetween(47_000, 50_000)
        ->and($loudest)->toBeGreaterThan(0.01)
        ->and(test()->decoder->error())->toBeNull();
});

it('goes on from the place it is moved to, and writes silence when that is asked for', function () {
    test()->decoder->open(test()->clip, new SoundFormat(48_000, 2));

    while (test()->decoder->nextPicture()) {
        continue;
    }

    expect(test()->decoder->seek(0.8))->toBeTrue();

    do {
        expect(test()->decoder->nextPicture())->toBeTrue();
    } while (test()->decoder->pictureTime() < 0.799);

    expect(heldColor())->toBe('blue')
        ->and(test()->decoder->pictureTime())->toEqualWithDelta(0.8, 0.04)
        ->and(test()->decoder->nextSound())->toBeTrue();

    $wrote = test()->decoder->writeSound(test()->sound, 12_000, true);
    expect($wrote)->toBeGreaterThan(0)
        ->and(trim(posi_mem_read(test()->sound, $wrote * 8, 0), "\0"))->toBe('');
});

it('says why a file cannot be decoded', function (string $file, string $error) {
    expect(test()->decoder->open($file, null))->toBeNull()
        ->and(test()->decoder->error())->toContain($error);
})->with([
    'missing' => ['/nowhere/missing.mp4', 'No such file'],
    'not media' => [__FILE__, 'Invalid data'],
]);
