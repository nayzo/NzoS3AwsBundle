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

use Aws\S3\S3Client;
use Nzo\S3AwsBundle\Exception\S3Exception;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * @internal
 */
final class S3ClientFactory
{
    public static function create(
        string $region,
        ?string $endpoint,
        bool $usePathStyleEndpoint,
        #[\SensitiveParameter] ?string $accessKey,
        #[\SensitiveParameter] ?string $secret,
    ): S3Client {
        if ('' === trim($region)) {
            throw new InvalidConfigurationException('The nzo_s3_aws.aws_region option must be a non-empty string.');
        }

        $options = [
            'version' => 'latest',
            'region' => $region,
            'use_path_style_endpoint' => $usePathStyleEndpoint,
        ];

        if (null !== $endpoint && '' !== $endpoint) {
            $parts = parse_url($endpoint);
            if (false === $parts || empty($parts['host']) || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
                throw new InvalidConfigurationException('The nzo_s3_aws.aws_endpoint option must be an absolute HTTP or HTTPS URL without credentials, a query, or a fragment.');
            }

            $options['endpoint'] = $endpoint;
        }

        if (null !== $accessKey || null !== $secret) {
            if (null === $accessKey || '' === trim($accessKey) || null === $secret || '' === trim($secret)) {
                throw new InvalidConfigurationException('Configure both aws_access_key and aws_secret as non-empty strings, or omit both to use the AWS credential chain.');
            }

            $options['credentials'] = ['key' => $accessKey, 'secret' => $secret];
        }

        try {
            return new S3Client($options);
        } catch (\Exception) {
            throw new S3Exception('Could not initialize the S3 client. Check the configured region and endpoint.');
        }
    }
}
