<?php

namespace App\Services;

use App\Models\PostMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

class MediaStorageService
{
    public const ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    public const MAX_SIZE_BYTES = 10 * 1024 * 1024; // 10 МБ

    /**
     * Загружает изображение в S3/MinIO и возвращает метаданные файла.
     *
     * @return array{disk: string, path: string, original_name: string, mime_type: string, size: int, url: string}
     */
    public function upload(UploadedFile $file, ?string $disk = null): array
    {
        $disk = $disk ?? config('filesystems.default', 's3');

        $mimeType = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        if (! in_array($mimeType, self::ALLOWED_MIMES, true)) {
            throw new InvalidArgumentException("Неподдерживаемый формат файла: {$mimeType}. Допустимы jpg, png, webp, gif.");
        }

        $size = (int) $file->getSize();
        if ($size <= 0 || $size > self::MAX_SIZE_BYTES) {
            throw new InvalidArgumentException('Размер файла должен быть от 1 байта до 10 МБ.');
        }

        $extension = $this->resolveExtension($file, $mimeType);
        $directory = sprintf('posts/%s/%s', now('UTC')->format('Y'), now('UTC')->format('m'));
        $filename = sprintf('%s.%s', Str::uuid()->toString(), $extension);

        $storedPath = Storage::disk($disk)->putFileAs(
            $directory,
            $file,
            $filename,
            ['visibility' => 'public']
        );

        if (! is_string($storedPath) || $storedPath === '') {
            throw new \RuntimeException('Не удалось загрузить файл в объектное хранилище.');
        }

        return [
            'disk' => $disk,
            'path' => $storedPath,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $mimeType,
            'size' => $size,
            'url' => $this->url($storedPath, $disk),
        ];
    }

    /**
     * Возвращает публичный URL файла.
     */
    public function url(string $path, ?string $disk = null): string
    {
        $disk = $disk ?? config('filesystems.default', 's3');
        $cleanPath = ltrim($path, '/');

        if ($disk === 's3') {
            $publicBaseUrl = config('filesystems.disks.s3.url');
            $trimmedBase = is_string($publicBaseUrl) ? rtrim(trim($publicBaseUrl), '/') : '';

            if ($trimmedBase === '' || $trimmedBase === '/media') {
                return '/media/'.$cleanPath;
            }

            return $trimmedBase.'/'.$cleanPath;
        }

        return Storage::disk($disk)->url($cleanPath);
    }

    /**
     * Удаляет файл из хранилища.
     */
    public function delete(PostMedia|string $mediaOrPath, ?string $disk = null): bool
    {
        if ($mediaOrPath instanceof PostMedia) {
            $disk = $mediaOrPath->disk ?: ($disk ?? config('filesystems.default', 's3'));
            $path = $mediaOrPath->path;
        } else {
            $disk = $disk ?? config('filesystems.default', 's3');
            $path = $mediaOrPath;
        }

        if ($path === '') {
            return false;
        }

        return Storage::disk($disk)->delete($path);
    }

    private function resolveExtension(UploadedFile $file, string $mimeType): string
    {
        $map = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        return $map[$mimeType] ?? strtolower($file->getClientOriginalExtension() ?: 'jpg');
    }
}
