<?php

use App\Services\Backups\CompatibleS3Adapter;
use AsyncAws\S3\S3Client;
use League\Flysystem\UnableToRetrieveMetadata;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

function sizeProbeAdapter(array $responses, string $prefix = ''): CompatibleS3Adapter
{
    $http = new MockHttpClient($responses);
    $client = new S3Client([
        'region' => 'auto',
        'endpoint' => 'https://r2.invalid',
        'accessKeyId' => 'synthetic-key',
        'accessKeySecret' => 'synthetic-secret',
        'pathStyleEndpoint' => 'true',
    ], null, $http);

    return new CompatibleS3Adapter($client, 'test-bucket', $prefix);
}

function sizeProbeList(string $key, int $size): MockResponse
{
    return new MockResponse(
        '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><IsTruncated>false</IsTruncated><Contents><Key>'.htmlspecialchars($key, ENT_XML1).'</Key><Size>'.$size.'</Size></Contents></ListBucketResult>',
        ['http_code' => 200, 'response_headers' => ['content-type: application/xml']],
    );
}

it('uses the HEAD size, including an empty object', function (int $size) {
    $adapter = sizeProbeAdapter([
        new MockResponse('', ['http_code' => 200, 'response_headers' => ['content-length: '.$size]]),
    ]);

    expect($adapter->fileSize('backup.zip')->fileSize())->toBe($size);
})->with([0, 1024]);

it('uses exact LIST size for a successful HEAD lacking ContentLength', function () {
    $adapter = sizeProbeAdapter([
        new MockResponse('', ['http_code' => 200]),
        sizeProbeList('drill/synthetic.zip', 176),
    ], 'drill');

    expect($adapter->fileSize('synthetic.zip')->fileSize())->toBe(176);
});

it('does not accept a neighbouring object', function () {
    $adapter = sizeProbeAdapter([
        new MockResponse('', ['http_code' => 200]),
        sizeProbeList('drill/synthetic.zip.other', 176),
    ], 'drill');

    expect(fn () => $adapter->fileSize('synthetic.zip'))->toThrow(UnableToRetrieveMetadata::class);
});

it('does not fall back after access is denied', function () {
    $adapter = sizeProbeAdapter([
        new MockResponse('<Error><Code>AccessDenied</Code></Error>', ['http_code' => 403]),
        sizeProbeList('synthetic.zip', 176),
    ]);

    expect(fn () => $adapter->fileSize('synthetic.zip'))->toThrow(UnableToRetrieveMetadata::class);
});
