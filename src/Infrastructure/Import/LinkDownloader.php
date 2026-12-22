<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Link\LinkAddress;
use Fluko\DocImport\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/** Downloads a file by a link. Only on request of an administrator or by the schedule an administrator has set. */
final class LinkDownloader
{
    private const SECONDS = 40;
    private const BYTES = 200 * MB_IN_BYTES;

    public function __construct(
        private readonly WorkFolder $folder,
        private readonly Logger $logger,
    ) {}

    /**
     * @throws ImportError
     */
    public function fetch(string $url): LinkFile
    {
        $address = LinkAddress::download($url) ?? ImportError::raise(ImportIssue::BadLink);
        $workFile = (string) $this->folder->received($this->folder->begin());
        $path = $this->folder->path($workFile);

        try {
            // The safe variant refuses addresses inside the network of the server, also after a redirect.
            $response = wp_safe_remote_get($address, [
                'timeout' => self::SECONDS,
                'stream' => true,
                'filename' => $path,
                'limit_response_size' => self::BYTES,
                // The default one tells the address of the site.
                'user-agent' => 'WordPress',
            ]);

            if (is_wp_error($response)) {
                $this->logger->warning('A file could not be downloaded by a link.', ['error' => $response->get_error_code()]);
                ImportError::raise(ImportIssue::LinkFailed);
            }

            $status = (int) wp_remote_retrieve_response_code($response);

            if ($status !== 200) {
                $this->logger->warning('A file could not be downloaded by a link.', ['status' => $status]);
                ImportError::raise(match (true) {
                    in_array($status, [401, 403], true) => ImportIssue::LinkClosed,
                    in_array($status, [404, 410], true) => ImportIssue::LinkMissing,
                    default => ImportIssue::LinkFailed,
                });
            }

            clearstatcache(true, $path);
            $type = wp_remote_retrieve_header($response, 'content-type');

            // A page with a sign-in form or with a viewer instead of the file.
            if (is_string($type) && str_contains($type, 'text/html')) {
                ImportError::raise(ImportIssue::LinkClosed);
            }

            // The answer is cut at the limit.
            if (filesize($path) >= self::BYTES) {
                ImportError::raise(ImportIssue::LinkFailed);
            }

            $disposition = wp_remote_retrieve_header($response, 'content-disposition');

            return new LinkFile($workFile, self::name(is_string($disposition) ? $disposition : '', $address), self::mark($path));
        } catch (\Throwable $error) {
            $this->folder->delete($workFile);

            throw $error;
        }
    }

    private static function name(string $disposition, string $url): string
    {
        $name = match (true) {
            preg_match("/filename\\*=UTF-8''([^;]+)/i", $disposition, $match) === 1 => rawurldecode($match[1]),
            preg_match('/filename="?([^";]+)/i', $disposition, $match) === 1 => $match[1],
            default => rawurldecode(basename((string) wp_parse_url($url, PHP_URL_PATH))),
        };
        $name = sanitize_text_field(wp_check_invalid_utf8($name, true));

        return $name === '' ? 'document' : $name;
    }

    /** An archive made anew has other dates inside, so only the content counts. */
    private static function mark(string $path): string
    {
        $zip = new \ZipArchive();

        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return (string) md5_file($path);
        }

        $parts = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $part = $zip->statIndex($index);

            // Who saved the file and when.
            if ($part !== false && ! str_starts_with($part['name'], 'docProps/')) {
                $parts[$part['name']] = $part['crc'];
            }
        }

        ksort($parts);

        return md5((string) wp_json_encode($parts));
    }
}
