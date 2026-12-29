<?php
/**
 * Summary queue: when a post is published, or a published post's title or text changes,
 * sends {"post_id": <id>} to the summary queue in Amazon SQS, for the summarizer
 * (Phase 2 step 1.4). When tracing is on and a span is active, the W3C trace context
 * goes with it as the message attribute traceparent, so the summarizer's spans join the
 * publish request's trace.
 *
 * Registers no hook when no queue URL is set, so the same image runs unchanged on sites
 * without the pipeline. A failed send is logged (the error's class and code only, since
 * its message holds the queue URL and account ID) and never stops the post from saving;
 * the client does not retry, so a save never waits on back-off.
 *
 * PENDING the operator (Phase 2 step 1.4 spec, tied to step 2.3's decision 1): an update
 * that leaves the title and text unchanged, such as the summarizer saving the summary
 * itself, sends nothing, so a summary never queues its post again. The plan says "on
 * publish or update", so this is a departure until the decision is answered.
 *
 * Settings:
 *   SUMMARY_QUEUE_URL       the queue's URL; unset, the plugin does nothing.
 *   SUMMARY_QUEUE_ENDPOINT  an SQS-compatible endpoint other than AWS's, for the ci
 *                           stand-in (which one is pending step 1.2's decision 2, whose
 *                           recommendation is Moto); unset in production, where the AWS
 *                           SDK's own endpoint for the region is used.
 *   SUMMARY_QUEUE_REGION    the queue's region (us-east-1 when unset).
 *   SUMMARY_QUEUE_KEY_FILE, SUMMARY_QUEUE_SECRET_FILE
 *                           files holding the access key (from Secrets Manager, step 1.2;
 *                           its scope is pending step 1.2's decision 7). Unset, a pod
 *                           role is used when one is configured (EKS Pod Identity or
 *                           IRSA), through those two providers only; with neither,
 *                           nothing is sent. The AWS SDK's default chain (environment
 *                           keys, shared files, instance metadata) is never used.
 *                           PENDING the operator: the step 1.4 spec's decision 2.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\SummaryQueue;

use Aws\Sqs\SqsClient;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a traceparent header value is valid by W3C Trace Context: version 00 to fe,
 * lower-case hexadecimal, and neither ID all zeros.
 *
 * @param string $traceparent The value.
 * @return bool
 */
function valid_traceparent( string $traceparent ): bool {
	if ( 1 !== preg_match( '/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}$/', $traceparent, $parts ) ) {
		return false;
	}
	return 'ff' !== $parts[1] && str_repeat( '0', 32 ) !== $parts[2] && str_repeat( '0', 16 ) !== $parts[3];
}

/**
 * The SendMessage arguments for a post.
 *
 * @param int    $post_id     The post's ID.
 * @param string $queue_url   The queue's URL.
 * @param string $traceparent The trace context, or an empty string when tracing is off.
 * @return array<string, mixed>
 */
function message( int $post_id, string $queue_url, string $traceparent ): array {
	$args = array(
		'QueueUrl'    => $queue_url,
		'MessageBody' => (string) wp_json_encode( array( 'post_id' => $post_id ) ),
	);
	if ( valid_traceparent( $traceparent ) ) {
		$args['MessageAttributes'] = array(
			'traceparent' => array(
				'DataType'    => 'String',
				'StringValue' => $traceparent,
			),
		);
	}
	return $args;
}

/**
 * Whether a saved post is to be summarized: a published post, newly published or with
 * a changed title or text. PENDING the operator (Phase 2 step 1.4 spec, tied to step
 * 2.3's decision 1): skipping updates that leave the title and text unchanged departs
 * from the plan's "on publish or update".
 *
 * @param object      $post        The post after the save.
 * @param bool        $update      Whether the save updated an existing post.
 * @param object|null $post_before The post before an update, or null.
 * @return bool
 */
function wanted( object $post, bool $update, ?object $post_before ): bool {
	if ( 'post' !== ( $post->post_type ?? '' ) || 'publish' !== ( $post->post_status ?? '' ) ) {
		return false;
	}
	if ( ! $update || null === $post_before || 'publish' !== ( $post_before->post_status ?? '' ) ) {
		return true;
	}
	return ( $post->post_title ?? '' ) !== ( $post_before->post_title ?? '' )
		|| ( $post->post_content ?? '' ) !== ( $post_before->post_content ?? '' );
}

/**
 * An error's class and code, for the log; never its message, which for an AWS error
 * holds the queue URL and so the account ID.
 *
 * @param \Throwable $error The error.
 * @return string
 */
function error_summary( \Throwable $error ): string {
	$code = $error instanceof \Aws\Exception\AwsException ? (string) $error->getAwsErrorCode() : (string) $error->getCode();
	return get_class( $error ) . ' code=' . $code;
}

/**
 * Sends a saved post's ID to the queue when it is to be summarized.
 *
 * @param int         $post_id     The post's ID.
 * @param object      $post        The post after the save.
 * @param bool        $update      Whether the save updated an existing post.
 * @param object|null $post_before The post before an update, or null.
 * @param string      $queue_url   The queue's URL, or an empty string.
 * @param string      $traceparent The trace context, or an empty string.
 * @param callable    $send        Sends the SendMessage arguments.
 * @phpstan-param callable(array<string, mixed>): mixed $send
 * @return bool True when the message was sent.
 */
function handle_post( int $post_id, object $post, bool $update, ?object $post_before, string $queue_url, string $traceparent, callable $send ): bool {
	if ( '' === $queue_url || ! wanted( $post, $update, $post_before ) ) {
		return false;
	}
	try {
		$send( message( $post_id, $queue_url, $traceparent ) );
	} catch ( \Throwable $error ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure goes to the log, which Loki collects; the post still saves.
		error_log( 'summary-queue: post ' . $post_id . ' not queued: ' . error_summary( $error ) );
		return false;
	}
	return true;
}

/**
 * The active span's trace context as a traceparent value, or an empty string when
 * tracing is off or no span is active.
 *
 * @return string
 */
function current_traceparent(): string {
	if ( 'true' !== strtolower( (string) getenv( 'OTEL_PHP_AUTOLOAD_ENABLED' ) ) ) {
		return '';
	}
	if ( ! class_exists( '\OpenTelemetry\API\Trace\Propagation\TraceContextPropagator' ) ) {
		return '';
	}
	$carrier = array();
	\OpenTelemetry\API\Trace\Propagation\TraceContextPropagator::getInstance()->inject( $carrier );
	$traceparent = $carrier['traceparent'] ?? '';
	return is_string( $traceparent ) ? $traceparent : '';
}

/**
 * An SQS client.
 *
 * @param string               $region   The region.
 * @param string               $endpoint An SQS-compatible endpoint, or an empty string for AWS's own.
 * @param array<string, mixed> $extra    More client settings (the tests' handler and credentials).
 * @return SqsClient
 */
function client( string $region, string $endpoint, array $extra = array() ): SqsClient {
	$config = array(
		'version' => '2012-11-05',
		'region'  => $region,
		// No retries and short timeouts, since the send runs inside the editor's save
		// request: the SDK's default retries with back-off can hold a save for about
		// 20 seconds.
		'retries' => 0,
		'http'    => array(
			'connect_timeout' => 2,
			'timeout'         => 5,
		),
	);
	if ( '' !== $endpoint ) {
		$config['endpoint'] = $endpoint;
	}
	return new SqsClient( array_merge( $config, $extra ) );
}

/**
 * The AWS SDK's providers for a pod role that is configured, and only those: the
 * container credential endpoint (EKS Pod Identity, AWS_CONTAINER_CREDENTIALS_FULL_URI)
 * and web identity (IRSA, AWS_WEB_IDENTITY_TOKEN_FILE with AWS_ROLE_ARN). Never the
 * SDK's default chain, so neither environment keys, the shared files nor the instance
 * metadata service is ever used. PENDING the operator: the Phase 2 step 1.4 spec's
 * decision 2 (recommendation C, which this follows).
 *
 * @param string $container_uri  AWS_CONTAINER_CREDENTIALS_FULL_URI.
 * @param string $web_token_file AWS_WEB_IDENTITY_TOKEN_FILE.
 * @param string $role_arn       AWS_ROLE_ARN.
 * @param string $region         The region, for STS.
 * @return array<string, callable>
 */
function pod_role_providers( string $container_uri, string $web_token_file, string $role_arn, string $region ): array {
	$providers = array();
	if ( '' !== $web_token_file && '' !== $role_arn ) {
		$providers['web-identity'] = new \Aws\Credentials\AssumeRoleWithWebIdentityCredentialProvider(
			array(
				'RoleArn'              => $role_arn,
				'WebIdentityTokenFile' => $web_token_file,
				'retries'              => 0,
				'client'               => new \Aws\Sts\StsClient(
					array(
						'version'     => 'latest',
						'region'      => $region,
						'credentials' => false,
						'retries'     => 0,
					)
				),
			)
		);
	}
	if ( '' !== $container_uri ) {
		$providers['container'] = \Aws\Credentials\CredentialProvider::ecsCredentials(
			array(
				'timeout' => 1,
				'retries' => 0,
			)
		);
	}
	return $providers;
}

/**
 * Where the client's credentials come from: the key files' access key, else a provider
 * chain of the configured pod role's providers, else null, when nothing is sent.
 *
 * @param array{key: string, secret: string}|null $keys      The access key from the files, or null.
 * @param array<string, callable>                 $providers The pod role's providers.
 * @return array{key: string, secret: string}|callable|null
 */
function credential_source( ?array $keys, array $providers ): array|callable|null {
	if ( null !== $keys ) {
		return $keys;
	}
	if ( array() === $providers ) {
		return null;
	}
	return \Aws\Credentials\CredentialProvider::memoize( \Aws\Credentials\CredentialProvider::chain( ...array_values( $providers ) ) );
}

/**
 * The access key from its two files, or null when either is unset or unreadable.
 *
 * @param string $key_file    The file holding the access key ID.
 * @param string $secret_file The file holding the secret access key.
 * @return array{key: string, secret: string}|null
 */
function credentials( string $key_file, string $secret_file ): ?array {
	if ( '' === $key_file || '' === $secret_file || ! is_readable( $key_file ) || ! is_readable( $secret_file ) ) {
		return null;
	}
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local secret files mounted by the chart, not URLs.
	$key    = trim( (string) file_get_contents( $key_file ) );
	$secret = trim( (string) file_get_contents( $secret_file ) );
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	if ( '' === $key || '' === $secret ) {
		return null;
	}
	return array(
		'key'    => $key,
		'secret' => $secret,
	);
}

/**
 * A sender that calls SendMessage with the client.
 *
 * @param SqsClient $client The client.
 * @return callable(array<string, mixed>): void
 */
function sender( SqsClient $client ): callable {
	return static function ( array $args ) use ( $client ): void {
		$client->sendMessage( $args );
	};
}

/**
 * The value of an environment variable, or an empty string.
 *
 * @param string $name The variable.
 * @return string
 */
function env( string $name ): string {
	$value = getenv( $name );
	return false === $value ? '' : trim( $value );
}

/**
 * Sends a saved post to the queue, with the settings from the environment.
 *
 * @param int         $post_id     The post's ID.
 * @param object      $post        The post.
 * @param bool        $update      Whether the save updated an existing post.
 * @param object|null $post_before The post before an update, or null.
 * @return bool True when the message was sent.
 */
function queue_saved_post( int $post_id, object $post, bool $update, ?object $post_before ): bool {
	$queue_url = env( 'SUMMARY_QUEUE_URL' );
	if ( '' === $queue_url ) {
		return false;
	}
	$region = env( 'SUMMARY_QUEUE_REGION' );
	$region = '' === $region ? 'us-east-1' : $region;
	$source = credential_source(
		credentials( env( 'SUMMARY_QUEUE_KEY_FILE' ), env( 'SUMMARY_QUEUE_SECRET_FILE' ) ),
		pod_role_providers( env( 'AWS_CONTAINER_CREDENTIALS_FULL_URI' ), env( 'AWS_WEB_IDENTITY_TOKEN_FILE' ), env( 'AWS_ROLE_ARN' ), $region )
	);
	if ( null === $source ) {
		if ( wanted( $post, $update, $post_before ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure goes to the log, which Loki collects; the post still saves.
			error_log( 'summary-queue: post ' . $post_id . ' not queued: no credentials (neither SUMMARY_QUEUE_KEY_FILE and SUMMARY_QUEUE_SECRET_FILE nor a pod role)' );
		}
		return false;
	}
	$send = static function ( array $args ) use ( $source, $region ): void {
		$send = sender( client( $region, env( 'SUMMARY_QUEUE_ENDPOINT' ), array( 'credentials' => $source ) ) );
		$send( $args );
	};
	return handle_post( $post_id, $post, $update, $post_before, $queue_url, current_traceparent(), $send );
}

/**
 * The wp_after_insert_post action, which runs once the post, its terms and its meta are
 * saved.
 *
 * @param int         $post_id     The post's ID.
 * @param object      $post        The post.
 * @param bool        $update      Whether the save updated an existing post.
 * @param object|null $post_before The post before an update, or null.
 */
function on_after_insert_post( $post_id, $post, $update, $post_before ): void {
	queue_saved_post( (int) $post_id, $post, (bool) $update, $post_before );
}

/**
 * Adds the hook, only when a queue URL is set, so the plugin does nothing at all on a
 * site without the pipeline.
 *
 * @param string $queue_url The queue's URL, or an empty string.
 */
function register( string $queue_url ): void {
	if ( '' === $queue_url ) {
		return;
	}
	add_action( 'wp_after_insert_post', __NAMESPACE__ . '\on_after_insert_post', 10, 4 );
}

register( env( 'SUMMARY_QUEUE_URL' ) );
