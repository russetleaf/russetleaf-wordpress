<?php
/**
 * Summary queue: when a post is published, or a published post's title or text changes,
 * sends {"post_id": <id>} to the summary queue in Amazon SQS, for the summarizer
 * (Phase 2 step 1.4). When tracing is on and a span is active, the W3C trace context
 * goes with it as the message attribute traceparent, so the summarizer's spans join the
 * publish request's trace.
 *
 * Does nothing when no queue URL is set, so the same image runs unchanged on sites
 * without the pipeline. A failed send is logged and never stops the post from saving.
 * An update that leaves the title and text unchanged, such as the summarizer saving the
 * summary itself, sends nothing, so a summary never queues its post again.
 *
 * Settings:
 *   SUMMARY_QUEUE_URL       the queue's URL; unset, the plugin does nothing.
 *   SUMMARY_QUEUE_ENDPOINT  an SQS-compatible endpoint other than AWS's, for the test
 *                           stand-ins (for example http://elasticmq:9324); unset in
 *                           production, where the AWS SDK's own endpoint for the region
 *                           is used.
 *   SUMMARY_QUEUE_REGION    the queue's region (us-east-1 when unset).
 *   SUMMARY_QUEUE_KEY_FILE, SUMMARY_QUEUE_SECRET_FILE
 *                           files holding the send-only access key (from Secrets
 *                           Manager, step 1.2); unset, the AWS SDK's default chain is
 *                           used, such as a pod role.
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
 * a changed title or text.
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
		error_log( 'summary-queue: post ' . $post_id . ' not queued: ' . $error->getMessage() );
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
		// Short timeouts, since the send runs inside the editor's save request.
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
 * The access key from its two files, or null for the AWS SDK's default chain when
 * either is unset or unreadable.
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
	$send = static function ( array $args ): void {
		$region      = env( 'SUMMARY_QUEUE_REGION' );
		$extra       = array();
		$credentials = credentials( env( 'SUMMARY_QUEUE_KEY_FILE' ), env( 'SUMMARY_QUEUE_SECRET_FILE' ) );
		if ( null !== $credentials ) {
			$extra['credentials'] = $credentials;
		}
		$send = sender( client( '' === $region ? 'us-east-1' : $region, env( 'SUMMARY_QUEUE_ENDPOINT' ), $extra ) );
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
 * Adds the hook.
 */
function register(): void {
	add_action( 'wp_after_insert_post', __NAMESPACE__ . '\on_after_insert_post', 10, 4 );
}

register();
