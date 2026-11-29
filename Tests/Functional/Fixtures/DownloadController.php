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

namespace Nzo\S3AwsBundle\Tests\Functional\Fixtures;

use Nzo\S3AwsBundle\S3\S3AwsHandler;
use Symfony\Component\HttpFoundation\RedirectResponse;

class DownloadController
{
    public function __construct(private readonly S3AwsHandler $storage)
    {
    }

    public function __invoke(): RedirectResponse
    {
        return new RedirectResponse($this->storage->presignedUrl('exports/report.csv', 120));
    }
}
