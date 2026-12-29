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
			throw new RuntimeException( 'queue unreachable' );
		};
		$log     = ini_set( 'error_log', '/dev/null' );
		try {
			$this->assertFalse( SummaryQueue\handle_post( 42, self::post(), false, null, self::QUEUE_URL, '', $failing ) );
		} finally {
			ini_set( 'error_log', false === $log ? '' : $log );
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

		$stand_in = SummaryQueue\client( 'us-east-1', 'http://elasticmq:9324', array( 'credentials' => false ) );
		$this->assertSame( 'http://elasticmq:9324', (string) $stand_in->getEndpoint() );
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
			$this->assertNull( SummaryQueue\credentials( '', '' ), 'unset: the SDK default chain, such as a pod role' );
			$this->assertNull( SummaryQueue\credentials( $dir . '/access_key_id', $dir . '/missing' ), 'a missing file: the default chain' );
		} finally {
			unlink( $dir . '/access_key_id' );
			unlink( $dir . '/secret_access_key' );
			rmdir( $dir );
		}
	}

	public function test_the_hook_runs_after_the_post_is_saved(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks']['wp_after_insert_post'] ?? array();
		$this->assertCount( 1, $hooks );
		$this->assertSame( 'RussetLeaf\SummaryQueue\on_after_insert_post', $hooks[0][0] );
		$this->assertSame( 4, $hooks[0][2], 'all four arguments, for the post before the update' );
	}

	public function test_the_hook_does_nothing_without_the_environment_variable(): void {
		putenv( 'SUMMARY_QUEUE_URL' );
		$this->assertFalse( SummaryQueue\queue_saved_post( 42, self::post(), false, null ) );
	}
}
