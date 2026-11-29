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

namespace Nzo\S3AwsBundle\Tests\S3;

use Aws\Command;
use Aws\CommandInterface;
use Aws\Exception\CredentialsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception as AwsS3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Nzo\S3AwsBundle\Exception\S3Exception;
use Nzo\S3AwsBundle\S3\S3AwsHandler;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

class S3AwsHandlerTest extends TestCase
{
    private const BUCKET = 'reports-bucket';
    private const KEY = 'reports/quarter 1.csv';
    private const ACCESS_KEY = 'test-access-key';
    private const SECRET = 'test-secret-that-must-not-appear';

    public function testUploadsLocalFileWithPrivateAcl(): void
    {
        $mock = new MockHandler([
            function (CommandInterface $command, RequestInterface $request): Result {
                $this->assertSame('PutObject', $command->getName());
                $this->assertSame(self::BUCKET, $command['Bucket']);
                $this->assertSame(self::KEY, $command['Key']);
                $this->assertSame('private', $command['ACL']);
                $this->assertSame('text/plain', $command['ContentType']);
                $this->assertSame(['report-id' => '42'], $command['Metadata']);
                $this->assertSame('text/plain', $request->getHeaderLine('Content-Type'));
                $this->assertSame('42', $request->getHeaderLine('x-amz-meta-report-id'));
                $this->assertSame(file_get_contents(__FILE__), (string) $request->getBody());

                return new Result(['ETag' => 'example-etag']);
            },
        ]);

        $result = $this->handler($mock)->uploadFile(self::KEY, __FILE__, contentType: 'text/plain', metadata: ['report-id' => '42']);

        $this->assertSame('example-etag', $result['ETag']);
    }

    public function testUploadsAResourceWithoutSendingAnAclAndLeavesItOpen(): void
    {
        $mock = new MockHandler([
            function (CommandInterface $command, RequestInterface $request): Result {
                $this->assertSame('PutObject', $command->getName());
                $this->assertSame(self::BUCKET, $command['Bucket']);
                $this->assertSame(self::KEY, $command['Key']);
                $this->assertFalse(isset($command['ACL']));
                $this->assertFalse($request->hasHeader('x-amz-acl'));
                $this->assertSame('data', (string) $request->getBody());

                return new Result();
            },
        ]);

        $stream = fopen('php://temp', 'w+b');
        $this->assertIsResource($stream);

        try {
            fwrite($stream, 'data');
            rewind($stream);
            $this->handler($mock)->uploadStream(self::KEY, $stream, acl: null);

            $this->assertIsResource($stream);
        } finally {
            fclose($stream);
        }
    }

    public function testUploadsAPsrStreamWithAnExplicitAcl(): void
    {
        $mock = new MockHandler([
            function (CommandInterface $command, RequestInterface $request): Result {
                $this->assertSame('bucket-owner-full-control', $request->getHeaderLine('x-amz-acl'));
                $this->assertSame('psr data', (string) $request->getBody());

                return new Result();
            },
        ]);

        $this->handler($mock)->uploadStream(self::KEY, Utils::streamFor('psr data'), acl: 'bucket-owner-full-control');
    }

    public function testRejectsMissingLocalFile(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('readable local file');
        $this->handler(new MockHandler())->uploadFile(self::KEY, __DIR__ . '/missing-file');
    }

    public function testRejectsAValueThatIsNotAStream(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stream must be readable');
        $this->handler(new MockHandler())->uploadStream(self::KEY, 'data');
    }

    public function testRejectsAnUnknownAcl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected an S3 canned ACL or null.');
        $this->handler(new MockHandler())->uploadFile(self::KEY, __FILE__, acl: 'public');
    }

    public function testRejectsAnEmptyObjectKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('object key cannot be empty');
        $this->handler(new MockHandler())->delete('');
    }

    public function testDeletesTheObjectFromTheConfiguredBucket(): void
    {
        $mock = new MockHandler([new Result()]);
        $this->handler($mock)->delete(self::KEY);

        $this->assertSame('DeleteObject', $mock->getLastCommand()->getName());
        $this->assertSame(self::BUCKET, $mock->getLastCommand()['Bucket']);
        $this->assertSame(self::KEY, $mock->getLastCommand()['Key']);
        $this->assertSame('DELETE', $mock->getLastRequest()->getMethod());
    }

    public function testChecksExistenceWithHeadObjectAndTreats404AsMissing(): void
    {
        $mock = new MockHandler([new Result(), self::awsError(404)]);
        $handler = $this->handler($mock);

        $this->assertTrue($handler->exists(self::KEY));
        $this->assertSame('HeadObject', $mock->getLastCommand()->getName());
        $this->assertSame(self::BUCKET, $mock->getLastCommand()['Bucket']);
        $this->assertSame(self::KEY, $mock->getLastCommand()['Key']);
        $this->assertSame('HEAD', $mock->getLastRequest()->getMethod());
        $this->assertFalse($handler->exists(self::KEY));
    }

    public function testForbiddenIsAnErrorAndDoesNotExposeTheAwsRequest(): void
    {
        $handler = $this->handler(new MockHandler([self::awsError(403)]));

        try {
            $handler->exists(self::KEY);
            $this->fail('A forbidden response must not be treated as a missing object.');
        } catch (S3Exception $error) {
            $this->assertSame(403, $error->getCode());
            $this->assertSame('Could not check the existence of the S3 object.', $error->getMessage());
            $this->assertNull($error->getPrevious());
            $this->assertStringNotContainsString(self::SECRET, (string) $error);
            $this->assertStringNotContainsString(self::ACCESS_KEY, (string) $error);
        }
    }

    public function testPresignsAGetRequestWithoutSendingIt(): void
    {
        $mock = new MockHandler();
        $client = $this->client($mock);
        $method = null;
        $client->getHandlerList()->appendSign(static function (callable $next) use (&$method): callable {
            return static function (CommandInterface $command, RequestInterface $request) use ($next, &$method): mixed {
                $method = $request->getMethod();

                return $next($command, $request);
            };
        });
        $handler = new S3AwsHandler($client, self::BUCKET);

        foreach ([1, 600, 604800] as $seconds) {
            $url = $handler->presignedUrl(self::KEY, $seconds);
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

            $this->assertSame('GET', $method);
            $this->assertNull($mock->getLastRequest());
            $this->assertSame('https', parse_url($url, \PHP_URL_SCHEME));
            $this->assertSame('reports-bucket.s3.eu-west-1.amazonaws.com', parse_url($url, \PHP_URL_HOST));
            $this->assertSame('/reports/quarter%201.csv', parse_url($url, \PHP_URL_PATH));
            $this->assertSame((string) $seconds, $query['X-Amz-Expires']);
            $this->assertSame('AWS4-HMAC-SHA256', $query['X-Amz-Algorithm']);
            $this->assertStringStartsWith(self::ACCESS_KEY . '/', $query['X-Amz-Credential']);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $query['X-Amz-Signature']);
            $this->assertStringNotContainsString(self::SECRET, $url);
        }
    }

    /**
     * @dataProvider invalidLifetimes
     */
    public function testRejectsInvalidPresignedUrlLifetime(int $seconds): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('lifetime must be between 1 and 604800 seconds');
        $this->handler(new MockHandler())->presignedUrl(self::KEY, $seconds);
    }

    public static function invalidLifetimes(): iterable
    {
        yield 'negative' => [-1];
        yield 'zero' => [0];
        yield 'over a week' => [604801];
    }

    public function testWrapsCredentialProviderFailuresDuringPresigning(): void
    {
        $client = new S3Client([
            'version' => 'latest',
            'region' => 'eu-west-1',
            'handler' => new MockHandler(),
            'credentials' => static fn (): RejectedPromise => new RejectedPromise(new CredentialsException(self::SECRET)),
        ]);

        try {
            (new S3AwsHandler($client, self::BUCKET))->presignedUrl(self::KEY);
            $this->fail('The missing credentials must prevent presigning.');
        } catch (S3Exception $error) {
            $this->assertSame('Could not sign a download URL for the S3 object.', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
    }

    public function testHandlerDumpsDoNotExposeCredentials(): void
    {
        $handler = $this->handler(new MockHandler());
        $dump = (new CliDumper())->dump((new VarCloner())->cloneVar($handler), true);

        $this->assertStringContainsString('[redacted]', $dump);
        $this->assertStringNotContainsString(self::SECRET, $dump);
        $this->assertStringNotContainsString(self::ACCESS_KEY, $dump);
        $this->assertStringNotContainsString(self::SECRET, var_export($handler->__debugInfo(), true));

        $this->expectException(\LogicException::class);
        serialize($handler);
    }

    private function handler(MockHandler $mock): S3AwsHandler
    {
        return new S3AwsHandler($this->client($mock), self::BUCKET);
    }

    private function client(MockHandler $mock): S3Client
    {
        return new S3Client([
            'version' => 'latest',
            'region' => 'eu-west-1',
            'handler' => $mock,
            'credentials' => ['key' => self::ACCESS_KEY, 'secret' => self::SECRET],
        ]);
    }

    private static function awsError(int $status): AwsS3Exception
    {
        return new AwsS3Exception(self::SECRET, new Command('HeadObject'), [
            'request' => new Request('HEAD', 'https://example.test', ['Authorization' => self::ACCESS_KEY]),
            'response' => new Response($status, [], self::SECRET),
            'code' => 404 === $status ? 'NotFound' : 'AccessDenied',
        ]);
    }
}
