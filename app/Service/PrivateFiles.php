<?php

namespace App\Service;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** Papers that must never have a public address (NID, payment slips): kept on the private disk, opened only through a checked route. */
class PrivateFiles
{
    public const RULES = ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'];

    public static function store(UploadedFile $file, string $folder): string
    {
        $disk = Storage::disk('local');
        if (!$disk->exists("{$folder}/.htaccess")) { // the live web folder is the whole project, so close this one by itself too
            $disk->put("{$folder}/.htaccess", "Require all denied\n");
        }

        return $file->store($folder, 'local');
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            Storage::disk('local')->delete($path);
        }
    }

    public static function show(?string $path): Response
    {
        if (!$path || !Storage::disk('local')->exists($path)) {
            return response()->json(['status' => 'failed', 'message' => 'File not found', 'errors' => null], 404);
        }

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
    }
}
