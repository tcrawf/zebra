<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Update;

/**
 * A published zebra release.
 */
final readonly class Release
{
    /**
     * @param string $version Version number without the leading "v"
     * @param string $url Release page
     * @param string|null $downloadUrl Download URL for this installation, null if the release has no matching file
     * @param string|null $sha256 Expected SHA-256 checksum of the download, null if unknown
     */
    public function __construct(
        public string $version,
        public string $url,
        public ?string $downloadUrl = null,
        public ?string $sha256 = null
    ) {
    }

    public function isNewerThan(string $version): bool
    {
        return version_compare($this->version, $version, '>');
    }
}
