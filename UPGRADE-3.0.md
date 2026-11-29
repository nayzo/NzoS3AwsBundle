Upgrade from 2.x to 3.0
======================

Requirements
------------

Version 3 requires PHP 8.1 or later and Symfony 6.4, 7 or 8. If you cannot meet those requirements, stay on version 2: `composer require nzo/s3-aws-bundle:^2.1`.

1. Review your bucket and credentials
-------------------------------------

The names `aws_region`, `aws_bucket`, `aws_endpoint`, `aws_access_key` and `aws_secret` have not changed. The region and bucket are required and must be non-empty strings. Custom endpoints must be absolute HTTP(S) URLs without credentials, a query, or a fragment.

You can keep the explicit credential pair, preferably using `%env(...)%`. Alternatively, remove **both** `aws_access_key` and `aws_secret` to use the AWS SDK's default credential chain. Configuring only one, or supplying empty credential strings, is an error. Use the SDK chain for temporary credentials that also need a session token.

For S3-compatible servers that need path-style addressing, set `use_path_style_endpoint: true`.

2. Keep using `uploadFile()`, with two checks
--------------------------------------------

Existing calls such as `$storage->uploadFile($key, $path)` or `$storage->uploadFile($key, $path, 'private')` still work with a readable local file. `uploadFile()` now declares a non-null `Aws\Result` return type. If you were passing a stream wrapper URL instead of a local path, open the source yourself and use `uploadStream()`.

When a bucket has ACLs disabled, pass `acl: null` to omit the ACL header. The default remains `private`; other ACL values must be S3 canned ACLs.

3. Catch the bundle exception
------------------------------

SDK failures now throw `Nzo\S3AwsBundle\Exception\S3Exception`, not the AWS SDK exception. Change any catch blocks that expect an AWS exception. `getCode()` gives the HTTP status when available (`0` otherwise). SDK messages, requests, and previous exceptions are deliberately omitted because they can expose signed URLs or credentials. Invalid input to an operation such as a missing local file throws `InvalidArgumentException`.

4. Inject the handler instead of fetching or building it
---------------------------------------------------------

Autowire `Nzo\S3AwsBundle\S3\S3AwsHandler` as before. `nzo_s3_aws` remains a private alias for explicit service wiring, not a service to fetch using `$container->get()`. If you build or extend the handler yourself, its constructor is now `__construct(S3Client $client, string $bucket)`. Match the new `uploadFile()` signature if you override it.

The bundle no longer registers `nzo_s3_aws.aws_*` container parameters. Use your own parameters or environment variables if other services also need those values. The extension and service definitions are now in `NzoS3AwsBundle`, using Symfony's `AbstractBundle` hooks.
