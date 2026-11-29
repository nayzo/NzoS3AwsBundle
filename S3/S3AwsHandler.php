<?php

/*
 * This file is part of the NzoS3AwsBundle package.
 *
 * (c) Ala Eddine Khefifi <alakfpro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Nzo\S3AwsBundle\S3;

use Aws\Exception\AwsException;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Stream;
use Nzo\S3AwsBundle\Exception\S3Exception;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

class S3AwsHandler
{
    private const MAX_PRESIGNED_URL_LIFETIME = 604800;
    private const CANNED_ACLS = ['private', 'public-read', 'public-read-write', 'authenticated-read', 'aws-exec-read', 'bucket-owner-read', 'bucket-owner-full-control'];

    public function __construct(
        #[\SensitiveParameter] private readonly S3Client $client,
        private readonly string $bucket,
    ) {
        if ('' === trim($bucket)) {
            throw new InvalidConfigurationException('The nzo_s3_aws.aws_bucket option must be a non-empty string.');
        }
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'bucket' => $this->bucket,
            // Symfony's dumper merges debug information with the object's properties.
            "\0" . self::class . "\0client" => '[redacted]',
        ];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new \LogicException('The S3 handler cannot be serialized.');
    }

    /**
     * @param array<string, string> $metadata
     */
    public function uploadFile(string $fileName, string $filePath, ?string $acl = 'private', ?string $contentType = null, array $metadata = []): Result
    {
        if ('' === $filePath || !stream_is_local($filePath) || !is_file($filePath) || !is_readable($filePath)) {
            throw new \InvalidArgumentException('The upload path must point to a readable local file.');
        }

        return $this->putObject($fileName, ['SourceFile' => $filePath], $acl, $contentType, $metadata);
    }

    /**
     * @param resource|StreamInterface $stream
     * @param array<string, string>    $metadata
     */
    public function uploadStream(string $key, mixed $stream, ?string $acl = 'private', ?string $contentType = null, array $metadata = []): Result
    {
        $isResource = \is_resource($stream) && 'stream' === get_resource_type($stream);
        if (!$isResource && !$stream instanceof StreamInterface) {
            throw new \InvalidArgumentException('The upload stream must be readable.');
        }

        $body = $isResource ? new Stream($stream) : $stream;

        try {
            if (!$body->isReadable()) {
                throw new \InvalidArgumentException('The upload stream must be readable.');
            }

            return $this->putObject($key, ['Body' => $body], $acl, $contentType, $metadata);
        } finally {
            if ($isResource) {
                // The caller still owns the resource after the upload.
                $body->detach();
            }
        }
    }

    public function delete(string $key): void
    {
        $arguments = $this->objectArguments($key);

        try {
            $this->client->deleteObject($arguments);
        } catch (\Exception $error) {
            throw self::operationFailed('delete', $error);
        }
    }

    public function exists(string $key): bool
    {
        $arguments = $this->objectArguments($key);

        try {
            $this->client->headObject($arguments);

            return true;
        } catch (\Exception $error) {
            if ($error instanceof AwsException && 404 === $error->getStatusCode()) {
                return false;
            }

            throw self::operationFailed('check the existence of', $error);
        }
    }

    public function presignedUrl(string $key, int $expiresIn = 900): string
    {
        if ($expiresIn < 1 || $expiresIn > self::MAX_PRESIGNED_URL_LIFETIME) {
            throw new \InvalidArgumentException('The presigned URL lifetime must be between 1 and 604800 seconds.');
        }

        $arguments = $this->objectArguments($key);

        try {
            $command = $this->client->getCommand('GetObject', $arguments);
            $start = time();

            return (string) $this->client->createPresignedRequest($command, $start + $expiresIn, ['start_time' => $start])->getUri();
        } catch (\Exception $error) {
            throw self::operationFailed('sign a download URL for', $error);
        }
    }

    /**
     * @param array{SourceFile: string}|array{Body: StreamInterface} $source
     * @param array<string, string>                                  $metadata
     */
    private function putObject(string $key, array $source, ?string $acl, ?string $contentType, array $metadata): Result
    {
        $arguments = $this->objectArguments($key) + $source;

        if (null !== $acl) {
            if (!\in_array($acl, self::CANNED_ACLS, true)) {
                throw new \InvalidArgumentException('Expected an S3 canned ACL or null.');
            }

            $arguments['ACL'] = $acl;
        }

        if (null !== $contentType) {
            $arguments['ContentType'] = $contentType;
        }

        if ([] !== $metadata) {
            $arguments['Metadata'] = $metadata;
        }

        try {
            return $this->client->putObject($arguments);
        } catch (\Exception $error) {
            throw self::operationFailed('upload', $error);
        }
    }

    /**
     * @return array{Bucket: string, Key: string}
     */
    private function objectArguments(string $key): array
    {
        if ('' === $key) {
            throw new \InvalidArgumentException('The S3 object key cannot be empty.');
        }

        return ['Bucket' => $this->bucket, 'Key' => $key];
    }

    private static function operationFailed(string $operation, \Exception $error): S3Exception
    {
        // The SDK can include signed requests and server responses in its exceptions.
        return new S3Exception('Could not ' . $operation . ' the S3 object.', $error instanceof AwsException ? ($error->getStatusCode() ?? 0) : 0);
    }
}
