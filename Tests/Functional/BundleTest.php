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

namespace Nzo\S3AwsBundle\Tests\Functional;

use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use Nzo\S3AwsBundle\S3\S3AwsHandler;
use Nzo\S3AwsBundle\Tests\Functional\Fixtures\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

class BundleTest extends TestCase
{
    private const STORAGE_ENV = 'NZO_S3_AWS_TEST_KEY';
    private const SECRET_ENV = 'NZO_S3_AWS_TEST_SECRET';
    private const PATH_STYLE_ENV = 'NZO_S3_AWS_TEST_PATH_STYLE';

    private string $cacheDir;
    private ?TestKernel $kernel = null;
    /** @var array<string, ?string> */
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/nzo_s3_aws_' . bin2hex(random_bytes(8));
        // If a test misconfigures credentials, the SDK must not contact instance metadata.
        $this->setEnvironment('AWS_EC2_METADATA_DISABLED', 'true');
        $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_FULL_URI', null);
        $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', null);
        $this->setEnvironment('AWS_SHARED_CREDENTIALS_FILE', $this->cacheDir . '/no-shared-config');
        $this->setEnvironment('AWS_CONFIG_FILE', $this->cacheDir . '/no-aws-config');
        $this->setEnvironment('AWS_ENDPOINT_URL_S3', null);
        $this->setEnvironment('AWS_ENDPOINT_URL', null);
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        (new Filesystem())->remove($this->cacheDir);

        foreach ($this->previousEnvironment as $name => $value) {
            putenv(null === $value ? $name : $name . '=' . $value);
        }
    }

    public function testContainerAutowiresTheHandlerAndReusesAPrivateClient(): void
    {
        $container = $this->boot([
            'aws_access_key' => 'configured-key',
            'aws_secret' => 'configured-secret',
            'aws_endpoint' => 'https://s3.example.test',
            'use_path_style_endpoint' => true,
        ])->getContainer();

        $this->assertFalse($container->has('nzo_s3_aws.client'));
        $testContainer = $container->get('test.service_container');
        $client = $testContainer->get('nzo_s3_aws.client');
        $this->assertInstanceOf(S3Client::class, $client);
        $this->assertSame($client, $testContainer->get('nzo_s3_aws.client'));
        $this->assertSame('eu-west-1', $client->getRegion());
        $this->assertSame('https://s3.example.test', (string) $client->getEndpoint());

        $handler = $testContainer->get(S3AwsHandler::class);
        $this->assertSame($handler, $testContainer->get('nzo_s3_aws'));
        $mock = new MockHandler([new Result(), new Result()]);
        $client->getHandlerList()->setHandler($mock);

        $this->assertTrue($handler->exists('exports/report.csv'));
        $handler->delete('exports/report.csv');
        $this->assertCount(0, $mock);
        $this->assertSame('/test-bucket/exports/report.csv', $mock->getLastRequest()->getUri()->getPath());
    }

    public function testExplicitCredentialsAndPathStyleCanBeReadAtRuntime(): void
    {
        $kernel = $this->boot([
            'aws_access_key' => '%env(' . self::STORAGE_ENV . ')%',
            'aws_secret' => '%env(' . self::SECRET_ENV . ')%',
            'aws_endpoint' => 'https://s3.example.test:9443',
            'use_path_style_endpoint' => '%env(bool:' . self::PATH_STYLE_ENV . ')%',
        ]);
        $this->setEnvironment(self::STORAGE_ENV, 'runtime-key');
        $this->setEnvironment(self::SECRET_ENV, 'runtime-secret');
        $this->setEnvironment(self::PATH_STYLE_ENV, 'true');

        $url = $this->requestDownload($kernel);
        $this->assertStringStartsWith('https://s3.example.test:9443/test-bucket/exports/report.csv?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('runtime-key/', $query['X-Amz-Credential']);
        $this->assertSame('120', $query['X-Amz-Expires']);
        $this->assertStringNotContainsString('runtime-secret', $url);
    }

    public function testOmittingCredentialsUsesTheSdkDefaultChainIncludingTheSessionToken(): void
    {
        $this->setEnvironment('AWS_ACCESS_KEY_ID', 'chain-test-key');
        $this->setEnvironment('AWS_SECRET_ACCESS_KEY', 'chain-test-secret');
        $this->setEnvironment('AWS_SESSION_TOKEN', 'chain-test-session-token');

        $url = $this->requestDownload($this->boot());
        $this->assertSame('test-bucket.s3.eu-west-1.amazonaws.com', parse_url($url, \PHP_URL_HOST));
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('chain-test-key/', $query['X-Amz-Credential']);
        $this->assertSame('chain-test-session-token', $query['X-Amz-Security-Token']);
    }

    public function testDumpingTheAutowirableHandlerHidesCredentials(): void
    {
        $kernel = $this->boot([
            'aws_access_key' => 'test-key-to-hide',
            'aws_secret' => 'test-secret-to-hide',
        ]);
        $handler = $kernel->getContainer()->get('test.service_container')->get(S3AwsHandler::class);
        $handler->presignedUrl('exports/report.csv');

        $dump = (new CliDumper())->dump((new VarCloner())->cloneVar($handler), true);
        $this->assertStringNotContainsString('test-key-to-hide', $dump);
        $this->assertStringNotContainsString('test-secret-to-hide', $dump);

        ob_start();
        try {
            var_dump($handler);
        } finally {
            $dump = ob_get_clean();
        }
        $this->assertStringNotContainsString('test-key-to-hide', $dump);
        $this->assertStringNotContainsString('test-secret-to-hide', $dump);
    }

    /**
     * @dataProvider invalidConfiguration
     *
     * @param array<string, mixed> $config
     */
    public function testRejectsInvalidConfiguration(array $config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->boot($config, withDefaults: false);
    }

    public static function invalidConfiguration(): iterable
    {
        yield 'missing bucket' => [['aws_region' => 'eu-west-1'], 'aws_bucket'];
        yield 'missing region' => [['aws_bucket' => 'test-bucket'], 'aws_region'];
        yield 'empty bucket' => [['aws_region' => 'eu-west-1', 'aws_bucket' => ' '], 'Expected a non-empty string'];
        yield 'access key alone' => [
            ['aws_region' => 'eu-west-1', 'aws_bucket' => 'test-bucket', 'aws_access_key' => 'key-alone'],
            'Configure both aws_access_key and aws_secret',
        ];
        yield 'secret alone' => [
            ['aws_region' => 'eu-west-1', 'aws_bucket' => 'test-bucket', 'aws_secret' => 'secret-alone'],
            'Configure both aws_access_key and aws_secret',
        ];
    }

    public function testRejectsEmptyResolvedCredentialsWithoutExposingTheConfiguredKey(): void
    {
        $kernel = $this->boot([
            'aws_access_key' => 'key-not-to-expose',
            'aws_secret' => '%env(' . self::SECRET_ENV . ')%',
        ]);
        $this->setEnvironment(self::SECRET_ENV, '');

        try {
            $this->requestDownload($kernel);
            $this->fail('An empty resolved secret must be rejected.');
        } catch (InvalidConfigurationException $error) {
            $this->assertStringContainsString('Configure both aws_access_key and aws_secret as non-empty strings', $error->getMessage());
            $this->assertStringNotContainsString('key-not-to-expose', (string) $error);
        }
    }

    public function testRejectsAnEndpointWithEmbeddedCredentialsWithoutEchoingTheUrl(): void
    {
        $kernel = $this->boot(['aws_endpoint' => 'https://test:example-secret@s3.example.test']);

        try {
            $this->requestDownload($kernel);
            $this->fail('An endpoint with embedded credentials must be rejected.');
        } catch (InvalidConfigurationException $error) {
            $this->assertStringContainsString('must be an absolute HTTP or HTTPS URL without credentials', $error->getMessage());
            $this->assertStringNotContainsString('example-secret', (string) $error);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function boot(array $config = [], bool $withDefaults = true): TestKernel
    {
        $this->kernel = new TestKernel($config + ($withDefaults ? ['aws_region' => 'eu-west-1', 'aws_bucket' => 'test-bucket'] : []), $this->cacheDir);
        $this->kernel->boot();

        return $this->kernel;
    }

    private function requestDownload(TestKernel $kernel): string
    {
        $response = $kernel->handle(Request::create('/download'), HttpKernelInterface::MAIN_REQUEST, false);
        $this->assertSame(302, $response->getStatusCode());

        return $response->headers->get('Location') ?? '';
    }

    private function setEnvironment(string $name, ?string $value): void
    {
        if (!\array_key_exists($name, $this->previousEnvironment)) {
            $previous = getenv($name);
            $this->previousEnvironment[$name] = false === $previous ? null : $previous;
        }

        putenv(null === $value ? $name : $name . '=' . $value);
    }
}
