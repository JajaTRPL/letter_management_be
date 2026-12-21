<?php

namespace App\Services;

use App\Models\MahasiswaProfile;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Profile assets (pas foto, tanda tangan, TTD + cap) on the public disk.
 *
 * Paths stored in the database come in several shapes (disk path, /storage
 * URL, /api/storage URL, absolute app URL). Everything here resolves them to
 * a public-disk path inside the allowed profile folders before touching the
 * disk, and refuses anything else.
 */
class ProfileAssetStorage
{
    private const PROFILE_ASSET_PREFIXES = [
        'profiles/fotos/',
        'profiles/signatures/',
        'signatures/',
    ];

    /**
     * Public-disk relative path for a stored profile asset value, or null when
     * the value is empty or points outside the profile asset folders.
     */
    public function diskPath(?string $filePath): ?string
    {
        $filePath = trim((string) $filePath);
        if ($filePath === '') {
            return null;
        }

        $filePath = str_replace('\\', '/', $filePath);
        $parts = parse_url($filePath);
        if ($parts === false) {
            return null;
        }

        if (isset($parts['scheme']) || isset($parts['host'])) {
            if (!$this->isLocalAppUrl($parts)) {
                return null;
            }

            $path = $parts['path'] ?? '';
        } else {
            $path = $filePath;
        }

        $path = str_replace('\\', '/', $path);
        for ($i = 0; $i < 3; $i++) {
            $decoded = rawurldecode($path);
            if ($decoded === $path) {
                break;
            }
            $path = $decoded;
        }

        $path = ltrim($path, '/');

        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        if (str_starts_with($path, 'api/storage/')) {
            $path = substr($path, strlen('api/storage/'));
        }

        $segments = array_values(array_filter(explode('/', $path), 'strlen'));
        if (
            $path === ''
            || str_contains($path, "\0")
            || in_array('.', $segments, true)
            || in_array('..', $segments, true)
            || $this->isConfiguredGlobalParafPath($path)
        ) {
            return null;
        }

        foreach (self::PROFILE_ASSET_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Whether any users / mahasiswa_profiles row still points at the file.
     * The current owner's rows count too, so a file reused across fields
     * (photo and signature) is never deleted while one field still uses it.
     */
    public function isReferenced(string $diskPath): bool
    {
        $candidates = $this->storageValueCandidates($diskPath);

        return User::query()
            ->where(function ($query) use ($candidates) {
                $query->whereIn('photo_path', $candidates)
                    ->orWhereIn('signature_path', $candidates);
            })
            ->exists()
            || MahasiswaProfile::query()
                ->where(function ($query) use ($candidates) {
                    $query->whereIn('pas_foto_path', $candidates)
                        ->orWhereIn('tanda_tangan_path', $candidates);
                })
                ->exists();
    }

    /**
     * Deletes a profile asset from the public disk. Never throws: failures
     * are logged so they cannot undo the request that triggered them.
     */
    public function deleteFile(?string $filePath, ?int $userId = null): void
    {
        $path = $this->diskPath($filePath);

        if (!$path) {
            if ($filePath) {
                Log::warning('Skipped deleting profile file outside allowed storage paths.', [
                    'user_id' => $userId,
                    'file_path' => $filePath,
                ]);
            }
            return;
        }

        try {
            if (Storage::disk('public')->exists($path) && !Storage::disk('public')->delete($path)) {
                Log::warning('Failed to delete profile file.', [
                    'user_id' => $userId,
                    'file_path' => $filePath,
                    'disk_path' => $path,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Exception while deleting profile file.', [
                'user_id' => $userId,
                'file_path' => $filePath,
                'disk_path' => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Stored asset values of a user (users + mahasiswa_profiles). Read this
     * before deleting the account: the rows are gone afterwards.
     *
     * @return list<string>
     */
    public function storedPathsFor(User $user): array
    {
        $profile = MahasiswaProfile::query()->where('user_id', $user->getKey())->first();

        return array_values(array_filter([
            $user->photo_path,
            $user->signature_path,
            $profile?->pas_foto_path,
            $profile?->tanda_tangan_path,
        ], static fn ($value): bool => is_string($value) && trim($value) !== ''));
    }

    /**
     * Removes the files of an account that has already been deleted: the
     * stored photo / signature values collected by storedPathsFor(), plus the
     * per-user stamped signature directory. A file another account still
     * points at is kept.
     *
     * @param list<string> $storedPaths
     */
    public function purgeDeletedUserAssets(int $userId, array $storedPaths): void
    {
        $seen = [];

        foreach ($storedPaths as $storedPath) {
            $diskPath = $this->diskPath($storedPath);
            if (!$diskPath || isset($seen[$diskPath])) {
                if (!$diskPath) {
                    $this->deleteFile($storedPath, $userId); // logs the skip
                }
                continue;
            }
            $seen[$diskPath] = true;

            if ($this->isReferenced($diskPath)) {
                Log::warning('Kept profile file of deleted user: still referenced by another account.', [
                    'user_id' => $userId,
                    'disk_path' => $diskPath,
                ]);
                continue;
            }

            $this->deleteFile($diskPath, $userId);
        }

        $stampedDirectory = AcademicSignatoryService::STAMPED_SIGNATURE_DIRECTORY . '/' . $userId;
        try {
            if (Storage::disk('public')->exists($stampedDirectory)) {
                Storage::disk('public')->deleteDirectory($stampedDirectory);
            }
        } catch (\Throwable $e) {
            Log::warning('Exception while deleting stamped signature directory of deleted user.', [
                'user_id' => $userId,
                'directory' => $stampedDirectory,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Every shape a stored value of $diskPath may take in the database.
     *
     * @return list<string>
     */
    public function storageValueCandidates(string $diskPath): array
    {
        $storageUrl = Storage::url($diskPath);
        $appUrl = rtrim((string) config('app.url'), '/');

        $candidates = [
            $diskPath,
            $storageUrl,
            ltrim($storageUrl, '/'),
            '/api/storage/' . ltrim($diskPath, '/'),
            'api/storage/' . ltrim($diskPath, '/'),
        ];

        if ($appUrl !== '') {
            $candidates[] = $appUrl . $storageUrl;
            $candidates[] = $appUrl . '/api/storage/' . ltrim($diskPath, '/');
        }

        return array_values(array_unique($candidates));
    }

    private function isLocalAppUrl(array $urlParts): bool
    {
        $host = $urlParts['host'] ?? null;
        if (!$host) {
            return false;
        }

        $scheme = strtolower((string) ($urlParts['scheme'] ?? ''));
        if ($scheme !== '' && !in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (!$appHost) {
            return false;
        }

        return strcasecmp($host, $appHost) === 0;
    }

    private function isConfiguredGlobalParafPath(string $diskPath): bool
    {
        $configured = config('surat.global_paraf_path');
        if (!is_string($configured) || trim($configured) === '') {
            return false;
        }

        $configuredPath = str_replace('\\', '/', trim($configured));
        $parts = parse_url($configuredPath);
        if ($parts === false) {
            return false;
        }

        $configuredPath = $parts['path'] ?? $configuredPath;
        $configuredPath = ltrim(str_replace('\\', '/', $configuredPath), '/');

        if (str_starts_with($configuredPath, 'storage/')) {
            $configuredPath = substr($configuredPath, strlen('storage/'));
        }

        if (str_starts_with($configuredPath, 'api/storage/')) {
            $configuredPath = substr($configuredPath, strlen('api/storage/'));
        }

        return $configuredPath !== '' && $configuredPath === $diskPath;
    }
}
