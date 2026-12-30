<?php
/**
 * Tests for the summary-queue must-use plugin.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\Sqs\SqsClient;
use PHPUnit\Framework\TestCase;
use RussetLeaf\SummaryQueue;

/**
 * The summary-queue plugin.
 */
final class SummaryQueueTest extends TestCase {

	private const QUEUE_URL   = 'https://sqs.us-east-1.amazonaws.com/000000000000/rl-onprem-summary';
	private const TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

	/**
	 * The arguments each call of the recording sender received.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $sent = array();

	/**
	 * A post as WordPress passes it to wp_after_insert_post.
	 *
	 * @param string $status  The post's status.
	 * @param string $type    The post's type.
	 * @param string $content The post's content.
	 * @param string $title   The post's title.
	 * @return object
	 */
	private static function post( string $status = 'publish', string $type = 'post', string $content = 'Body.', string $title = 'Title' ): object {
		return (object) array(
			'post_status'  => $status,
			'post_type'    => $type,
			'post_content' => $content,
			'post_title'   => $title,
		);
	}

	/**
	 * A sender that records what it is given.
	 *
	 * @return callable(array<string, mixed>): void
	 */
	private function recorder(): callable {
		return function ( array $args ): void {
			$this->sent[] = $args;
		};
	}

	public function test_publishing_a_post_sends_its_id(): void {
		$this->assertTrue( SummaryQueue\handle_post( 42, self::post(), false, null, self::QUEUE_URL, '', $this->recorder() ) );

		$this->assertCount( 1, $this->sent );
		$this->assertSame( self::QUEUE_URL, $this->sent[0]['QueueUrl'] );
		$this->assertSame( '{"post_id":42}', $this->sent[0]['MessageBody'] );
		$this->assertArrayNotHasKey( 'MessageAttributes', $this->sent[0], 'no trace context when tracing is off' );
	}

	public function test_the_trace_context_goes_in_a_message_attribute(): void {
		SummaryQueue\handle_post( 42, self::post(), false, null, self::QUEUE_URL, self::TRACEPARENT, $this->recorder() );

		$this->assertSame( '{"post_id":42}', $this->sent[0]['MessageBody'], 'the body holds the post ID only' );
		$this->assertSame(
			array(
				'traceparent' => array(
					'DataType'    => 'String',
					'StringValue' => self::TRACEPARENT,
				),
			),
			$this->sent[0]['MessageAttributes']
		);
	}

	public function test_a_malformed_traceparent_is_left_out(): void {
		SummaryQueue\handle_post( 42, self::post(), false, null, self::QUEUE_URL, 'not-a-traceparent', $this->recorder() );
		$this->assertArrayNotHasKey( 'MessageAttributes', $this->sent[0] );
	}

	public function test_without_a_queue_url_nothing_is_sent(): void {
		$this->assertFalse( SummaryQueue\handle_post( 42, self::post(), false, null, '', self::TRACEPARENT, $this->recorder() ) );
		$this->assertSame( array(), $this->sent );
	}

	public function test_drafts_pages_and_revisions_are_not_sent(): void {
		$this->assertFalse( SummaryQueue\handle_post( 1, self::post( 'draft' ), false, null, self::QUEUE_URL, '', $this->recorder() ) );
		$this->assertFalse( SummaryQueue\handle_post( 2, self::post( 'publish', 'page' ), false, null, self::QUEUE_URL, '', $this->recorder() ) );
		$this->assertFalse( SummaryQueue\handle_post( 3, self::post( 'inherit', 'revision' ), true, null, self::QUEUE_URL, '', $this->recorder() ) );
		$this->assertSame( array(), $this->sent );
	}

	public function test_an_update_that_changes_the_text_is_sent(): void {
		$before = self::post( 'publish', 'post', 'Old body.' );
		$this->assertTrue( SummaryQueue\handle_post( 42, self::post(), true, $before, self::QUEUE_URL, '', $this->recorder() ) );

		$before = self::post( 'publish', 'post', 'Body.', 'Old title' );
		$this->assertTrue( SummaryQueue\handle_post( 42, self::post(), true, $before, self::QUEUE_URL, '', $this->recorder() ) );
		$this->assertCount( 2, $this->sent );
	}

	public function test_a_draft_published_later_is_sent(): void {
		$before = self::post( 'draft' );
		$this->assertTrue( SummaryQueue\handle_post( 42, self::post(), true, $before, self::QUEUE_URL, '', $this->recorder() ) );
	}

	public function test_an_update_that_leaves_the_text_unchanged_is_not_sent(): void {
		// Such as the summarizer saving the summary itself, which would otherwise queue the post again.
		$this->assertFalse( SummaryQueue\handle_post( 42, self::post(), true, self::post(), self::QUEUE_URL, '', $this->recorder() ) );
		$this->assertSame( array(), $this->sent );
	}

	public function test_a_failed_send_never_stops_the_publish(): void {
		$failing = static function (): void {
			throw new RuntimeException( 'Error executing SendMessage on ' . self::QUEUE_URL, 7 );
		};
		$file    = tempnam( sys_get_temp_dir(), 'summary-queue-log' );
		$log     = ini_set( 'error_log', $file );
		try {
			$this->assertFalse( SummaryQueue\handle_post( 42, self::post(), false, null, self::QUEUE_URL, '', $failing ) );
		} finally {
			ini_set( 'error_log', false === $log ? '' : $log );
		}
		$line = (string) file_get_contents( $file );
		unlink( $file );
		$this->assertStringContainsString( 'summary-queue: post 42 not queued: RuntimeException code=7', $line );
		$this->assertStringNotContainsString( '000000000000', $line, 'the message, with the queue URL and account ID, is not logged' );
	}

	public function test_error_summary_gives_the_class_and_the_aws_error_code(): void {
		$command = new Aws\Command( 'SendMessage' );
		$error   = new Aws\Sqs\Exception\SqsException( 'Error on ' . self::QUEUE_URL, $command, array( 'code' => 'AWS.SimpleQueueService.NonExistentQueue' ) );
		$this->assertSame( 'Aws\Sqs\Exception\SqsException code=AWS.SimpleQueueService.NonExistentQueue', SummaryQueue\error_summary( $error ) );
	}

	public function test_a_retryable_error_is_not_retried(): void {
		$calls = 0;
		$mock  = new MockHandler();
		for ( $i = 0; $i < 3; $i++ ) {
			$mock->append(
				function ( CommandInterface $command ) use ( &$calls ) {
					++$calls;
					return new Aws\Sqs\Exception\SqsException(
						'busy',
						$command,
						array(
							'code'     => 'ServiceUnavailable',
							'response' => new GuzzleHttp\Psr7\Response( 503 ),
						)
					);
				}
			);
		}
		$client = SummaryQueue\client(
			'us-east-1',
			'',
			array(
				'handler'     => $mock,
				'credentials' => false,
			)
		);
		try {
			$client->sendMessage( SummaryQueue\message( 42, self::QUEUE_URL, '' ) );
			$this->fail( 'the error is not raised' );
		} catch ( Aws\Sqs\Exception\SqsException $error ) {
			$this->assertSame( 'ServiceUnavailable', $error->getAwsErrorCode() );
		}
		$this->assertSame( 1, $calls, 'no retries, so a save never waits on back-off' );
	}

	public function test_without_key_files_only_a_pod_role_is_used(): void {
		$this->assertNull( SummaryQueue\credential_source( null, array() ), 'no key files and no pod role: no send, so no instance-metadata probes' );
		$keys = array(
			'key'    => 'AKIDEXAMPLE',
			'secret' => 'example-secret',
		);
		$providers = SummaryQueue\pod_role_providers( 'http://169.254.170.23/v1/credentials', '', '', 'us-east-1' );
		$this->assertSame( $keys, SummaryQueue\credential_source( $keys, $providers ), 'the key files win' );
		$this->assertIsCallable( SummaryQueue\credential_source( null, $providers ) );
	}

	public function test_the_pod_role_providers_are_only_the_configured_ones(): void {
		$this->assertSame( array(), SummaryQueue\pod_role_providers( '', '', '', 'us-east-1' ), 'neither: no provider, so no metadata endpoint is called' );
		$this->assertSame(
			array( 'container' ),
			array_keys( SummaryQueue\pod_role_providers( 'http://169.254.170.23/v1/credentials', '', '', 'us-east-1' ) ),
			'EKS Pod Identity, through the container credential endpoint'
		);
		$this->assertSame(
			array( 'web-identity' ),
			array_keys( SummaryQueue\pod_role_providers( '', '/var/run/secrets/eks.amazonaws.com/serviceaccount/token', 'arn:aws:iam::000000000000:role/example', 'us-east-1' ) ),
			'IRSA'
		);
		$this->assertSame( array(), SummaryQueue\pod_role_providers( '', '/var/run/secrets/token', '', 'us-east-1' ), 'IRSA needs the role too' );
	}

	public function test_the_pod_role_path_never_takes_environment_keys(): void {
		putenv( 'AWS_ACCESS_KEY_ID=AKIDENVIRONMENT' );
		putenv( 'AWS_SECRET_ACCESS_KEY=environment-secret' );
		// An empty token file: the web-identity provider fails at once, without calling STS.
		$token = (string) tempnam( sys_get_temp_dir(), 'summary-queue-token' );
		try {
			$providers = SummaryQueue\pod_role_providers( '', $token, 'arn:aws:iam::000000000000:role/example', 'us-east-1' );
			$source    = SummaryQueue\credential_source( null, $providers );
			$this->assertIsCallable( $source );
			$this->expectException( Aws\Exception\CredentialsException::class );
			$source()->wait();
		} finally {
			putenv( 'AWS_ACCESS_KEY_ID' );
			putenv( 'AWS_SECRET_ACCESS_KEY' );
			unlink( $token );
		}
	}

	public function test_valid_traceparent(): void {
		$this->assertTrue( SummaryQueue\valid_traceparent( self::TRACEPARENT ) );
		$this->assertFalse( SummaryQueue\valid_traceparent( '' ) );
		$this->assertFalse( SummaryQueue\valid_traceparent( '00-00000000000000000000000000000000-00f067aa0ba902b7-01' ), 'an all-zero trace ID is invalid' );
		$this->assertFalse( SummaryQueue\valid_traceparent( '00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01' ), 'an all-zero span ID is invalid' );
		$this->assertFalse( SummaryQueue\valid_traceparent( 'ff-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01' ), 'version ff is invalid' );
		$this->assertFalse( SummaryQueue\valid_traceparent( '00-4BF92F3577B34DA6A3CE929D0E0E4736-00f067aa0ba902b7-01' ), 'upper case is invalid' );
	}

	public function test_without_tracing_there_is_no_traceparent(): void {
		// The tests run without OTEL_PHP_AUTOLOAD_ENABLED, so no span is active.
		$this->assertSame( '', SummaryQueue\current_traceparent() );
	}

	public function test_the_sqs_client_sends_the_message_to_the_queue_url(): void {
		$commands = array();
		$mock     = new MockHandler();
		$mock->append(
			function ( CommandInterface $command ) use ( &$commands ) {
				$commands[] = $command;
				return new Result( array( 'MessageId' => 'm-1' ) );
			}
		);
		$client = SummaryQueue\client(
			'us-east-1',
			'',
			array(
				'handler'     => $mock,
				'credentials' => false,
			)
		);
		$this->assertInstanceOf( SqsClient::class, $client );

		$sender = SummaryQueue\sender( $client );
		$sender( SummaryQueue\message( 42, self::QUEUE_URL, self::TRACEPARENT ) );

		$this->assertCount( 1, $commands );
		$this->assertSame( 'SendMessage', $commands[0]->getName() );
		$this->assertSame( self::QUEUE_URL, $commands[0]['QueueUrl'] );
		$this->assertSame( '{"post_id":42}', $commands[0]['MessageBody'] );
		$this->assertSame( self::TRACEPARENT, $commands[0]['MessageAttributes']['traceparent']['StringValue'] );
	}

	public function test_the_client_uses_aws_own_endpoint_unless_one_is_set(): void {
		$aws = SummaryQueue\client( 'us-east-1', '', array( 'credentials' => false ) );
		$this->assertSame( 'sqs.us-east-1.amazonaws.com', $aws->getEndpoint()->getHost() );

		// The stand-in's name is pending step 1.2's decision 2 (recommended: Moto).
		$stand_in = SummaryQueue\client( 'us-east-1', 'http://sqs-stand-in:9324', array( 'credentials' => false ) );
		$this->assertSame( 'http://sqs-stand-in:9324', (string) $stand_in->getEndpoint() );
	}

	public function test_credentials_come_from_the_two_files(): void {
		$dir = sys_get_temp_dir() . '/summary-queue-' . getmypid();
		mkdir( $dir );
		file_put_contents( $dir . '/access_key_id', "AKIDEXAMPLE\n" );
		file_put_contents( $dir . '/secret_access_key', "example-secret\n" );
		try {
			$this->assertSame(
				array(
					'key'    => 'AKIDEXAMPLE',
					'secret' => 'example-secret',
				),
				SummaryQueue\credentials( $dir . '/access_key_id', $dir . '/secret_access_key' )
			);
			$this->assertNull( SummaryQueue\credentials( '', '' ), 'unset: a pod role, if one is configured' );
			$this->assertNull( SummaryQueue\credentials( $dir . '/access_key_id', $dir . '/missing' ), 'a missing file: a pod role, if one is configured' );
		} finally {
			unlink( $dir . '/access_key_id' );
			unlink( $dir . '/secret_access_key' );
			rmdir( $dir );
		}
	}

	public function test_without_a_queue_url_no_hook_is_registered(): void {
		// The tests load the plugin without SUMMARY_QUEUE_URL.
		$this->assertArrayNotHasKey( 'wp_after_insert_post', $GLOBALS['russetleaf_test_hooks'] );
		SummaryQueue\register( '' );
		$this->assertArrayNotHasKey( 'wp_after_insert_post', $GLOBALS['russetleaf_test_hooks'] );
	}

	public function test_with_a_queue_url_the_hook_runs_after_the_post_is_saved(): void {
		SummaryQueue\register( self::QUEUE_URL );
		$hooks = $GLOBALS['russetleaf_test_hooks']['wp_after_insert_post'] ?? array();
		unset( $GLOBALS['russetleaf_test_hooks']['wp_after_insert_post'] );
		$this->assertCount( 1, $hooks );
		$this->assertSame( 'RussetLeaf\SummaryQueue\on_after_insert_post', $hooks[0][0] );
		$this->assertSame( 4, $hooks[0][2], 'all four arguments, for the post before the update' );
	}
}
