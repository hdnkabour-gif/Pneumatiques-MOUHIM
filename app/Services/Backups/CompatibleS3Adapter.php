<?php

namespace App\Services\Backups;

use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\FileAttributes;
use League\Flysystem\PathPrefixer;
use League\Flysystem\UnableToRetrieveMetadata;
use Throwable;

/**
 * Some S3-compatible HEAD responses do not expose ContentLength to AsyncAws.
 * Only fall back to LIST after a successful HEAD with a missing length.
 * Never treat an authentication/network error or a prefix neighbour as a size.
 */
final class CompatibleS3Adapter extends AsyncAwsS3Adapter
{
    private PathPrefixer $objectPrefixer;

    public function __construct(private S3Client $objectClient, private string $objectBucket, string $prefix = '')
    {
        parent::__construct($objectClient, $objectBucket, $prefix);
        $this->objectPrefixer = new PathPrefixer($prefix);
    }

    public function fileSize(string $path): FileAttributes
    {
        $key = $this->objectPrefixer->prefixPath($path);

        try {
            $head = $this->objectClient->headObject(['Bucket' => $this->objectBucket, 'Key' => $key]);
            $size = $head->getContentLength();

            if ($size !== null && $size >= 0) {
                return new FileAttributes($path, $size);
            }

            if ($size === null) {
                $listing = $this->objectClient->listObjectsV2(['Bucket' => $this->objectBucket, 'Prefix' => $key]);

                foreach ($listing->getContents() as $object) {
                    if ($object->getKey() !== $key) {
                        continue;
                    }

                    $listedSize = $object->getSize();
                    if ($listedSize !== null && $listedSize >= 0) {
                        return new FileAttributes($path, $listedSize);
                    }

                    break;
                }
            }
        } catch (Throwable $exception) {
            throw UnableToRetrieveMetadata::create($path, FileAttributes::ATTRIBUTE_FILE_SIZE, $exception->getMessage(), $exception);
        }

        throw UnableToRetrieveMetadata::fileSize($path);
    }
}
