<?php

namespace App\Bridge\Support;

final class DownloadedFile
{
    public function __construct(
        public readonly string $disk,
        public readonly string $path,
        public readonly ?string $mime,
        public readonly int $size,
        public readonly ?string $filename = null,
    ) {}

    public function absolutePath(): string
    {
        return \Illuminate\Support\Facades\Storage::disk($this->disk)->path($this->path);
    }

    public function delete(): void
    {
        \Illuminate\Support\Facades\Storage::disk($this->disk)->delete($this->path);
    }
}
