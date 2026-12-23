<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Keeps the uploaded file while the import runs. The random part of the name
 * is the real protection: nginx ignores .htaccess, and a file nobody can
 * guess cannot be downloaded.
 */
final class WorkFolder
{
    private const FOLDER = 'fluko-document-import';

    public function __construct(private readonly PluginInfo $info) {}

    /**
     * Keeps a copy of a file.
     *
     * @return string Name inside the folder.
     */
    public function keep(string $file): string
    {
        $name = $this->name(bin2hex(random_bytes(16)));
        $this->prepare();

        if (! copy($file, $this->path($name))) {
            throw new \RuntimeException('The file could not be copied to the work folder.');
        }

        return $name;
    }

    /** Starts a file that arrives in pieces. */
    public function begin(): string
    {
        $this->prepare();
        $key = bin2hex(random_bytes(16));

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- own folder in uploads.
        return touch($this->path($this->name($key))) ? $key : throw new \RuntimeException('The file could not be created in the work folder.');
    }

    /**
     * Adds a piece. A piece that came twice or out of turn is left out, the
     * answer tells where to go on from.
     *
     * @return int|null Size of what has arrived, null when there is no such file.
     */
    public function append(string $key, string $piece, int $offset): ?int
    {
        $file = $this->received($key);

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- WP_Filesystem cannot append.
        $target = $file === null ? false : fopen($this->path($file), 'r+b');
        $source = fopen($piece, 'rb');

        if ($target === false || $source === false || ! flock($target, LOCK_EX)) {
            return null;
        }

        fseek($target, 0, SEEK_END);
        $size = max(0, (int) ftell($target));

        if ($size === $offset) {
            $added = stream_copy_to_stream($source, $target);

            // A full disk leaves a half of the piece.
            if ($added === false || $added !== filesize($piece) || ! fflush($target)) {
                ftruncate($target, $size);

                throw new \RuntimeException('A piece of the file could not be saved.');
            }

            $size += $added;
        }

        fclose($source);
        fclose($target);
        // phpcs:enable

        return $size;
    }

    /**
     * Locks a small file that belongs to an import. The file stays for the
     * cleanup: deleting it here could take it from a request that waits.
     *
     * @return resource|null Close it to free the lock, null when another request holds it.
     */
    public function lock(int $importId)
    {
        $this->prepare();
        $path = $this->path($this->info->slug . '-lock-' . $importId);
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_touch -- WP_Filesystem has no locks.
        $file = fopen($path, 'cb');

        if ($file === false) {
            throw new \RuntimeException('The lock file could not be created in the work folder.');
        }

        if (flock($file, LOCK_EX | LOCK_NB)) {
            // The cleanup looks at the age.
            touch($path);

            return $file;
        }

        fclose($file);
        // phpcs:enable

        return null;
    }

    /** Name of a file that arrived in pieces, null when there is none. */
    public function received(string $key): ?string
    {
        return preg_match('/^[a-f0-9]{32}$/', $key) === 1 && is_file($this->path($this->name($key))) ? $this->name($key) : null;
    }

    /**
     * Puts a file into an archive of its own: every source is read from one.
     *
     * @param string $as Name inside the archive.
     */
    public function wrap(string $name, string $as): void
    {
        $path = $this->path($name);
        $zip = new \ZipArchive();

        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- own folder in uploads.
        if ($zip->open($path . '.new', \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true || ! $zip->addFile($path, $as) || ! $zip->close() || ! rename($path . '.new', $path)) {
            throw new \RuntimeException('The file could not be packed in the work folder.');
        }
    }

    public function path(string $name): string
    {
        return $this->folder() . '/' . basename($name);
    }

    public function delete(string $name): void
    {
        // Notes about the reading lie next to the file.
        foreach ($name === '' ? [] : [$name, ...array_map(static fn(string $suffix): string => $name . $suffix, DocumentStore::SUFFIXES)] as $file) {
            is_file($this->path($file)) && wp_delete_file($this->path($file));
        }
    }

    /**
     * Files older than the given age, whatever happened to their import.
     */
    public function deleteOlderThan(int $seconds): void
    {
        $files = glob($this->folder() . '/' . $this->info->slug . '-*');

        foreach ($files === false ? [] : $files as $file) {
            if ((int) filemtime($file) < time() - $seconds) {
                wp_delete_file($file);
            }
        }
    }

    private function name(string $key): string
    {
        return $this->info->slug . '-' . $key . '.zip';
    }

    private function prepare(): void
    {
        $folder = $this->folder();

        if (! is_dir($folder) && ! wp_mkdir_p($folder)) {
            throw new \RuntimeException('The work folder could not be created.');
        }

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own folder in uploads.
        foreach (['index.php' => "<?php\n// Silence is golden.\n", '.htaccess' => "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n"] as $name => $content) {
            if (! file_exists($folder . '/' . $name)) {
                file_put_contents($folder . '/' . $name, $content, LOCK_EX);
            }
        }
        // phpcs:enable
    }

    private function folder(): string
    {
        return wp_upload_dir(null, false)['basedir'] . '/' . self::FOLDER;
    }
}
