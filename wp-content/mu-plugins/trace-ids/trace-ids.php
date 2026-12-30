<?php
/**
 * Trace IDs: adds the active OpenTelemetry span's trace and span IDs to the PHP warnings
 * and notices WordPress writes to its log (standard error), so a log line in Loki leads
 * to its trace in Tempo. No packaged way exists for PHP's own error log.
 *
 * Active only when tracing is on (OTEL_PHP_AUTOLOAD_ENABLED=true) and a span is active;
 * otherwise PHP's error handling is left as it is.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\TraceIds;

defined( 'ABSPATH' ) || exit;

/**
 * A log message with the trace and span IDs in front, in logfmt.
 *
 * @param string $message  The message.
 * @param string $trace_id The trace ID (32 hexadecimal characters).
 * @param string $span_id  The span ID (16 hexadecimal characters).
 * @return string
 */
function with_ids( string $message, string $trace_id, string $span_id ): string {
	if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $trace_id ) || 1 !== preg_match( '/^[0-9a-f]{16}$/', $span_id ) ) {
		return $message;
	}
	if ( str_repeat( '0', 32 ) === $trace_id ) {
		return $message;
	}
	return 'trace_id=' . $trace_id . ' span_id=' . $span_id . ' ' . $message;
}

/**
 * PHP's name for an error level, as its own log lines use.
 *
 * @param int $level The error level.
 * @return string
 */
function level_name( int $level ): string {
	switch ( $level ) {
		case E_WARNING:
		case E_USER_WARNING:
			return 'PHP Warning';
		case E_NOTICE:
		case E_USER_NOTICE:
			return 'PHP Notice';
		case E_DEPRECATED:
		case E_USER_DEPRECATED:
			return 'PHP Deprecated';
		default:
			return 'PHP Error';
	}
}

/**
 * The active span's IDs, or empty strings.
 *
 * @return array{0: string, 1: string}
 */
function current_ids(): array {
	if ( ! class_exists( '\OpenTelemetry\API\Trace\Span' ) ) {
		return array( '', '' );
	}
	$context = \OpenTelemetry\API\Trace\Span::getCurrent()->getContext();
	if ( ! $context->isValid() ) {
		return array( '', '' );
	}
	return array( $context->getTraceId(), $context->getSpanId() );
}

/**
 * The error handler: writes the line with the IDs when a span is active, else leaves
 * the error to PHP.
 *
 * @param int    $level   The error level.
 * @param string $message The message.
 * @param string $file    The file.
 * @param int    $line    The line.
 * @return bool True when the line was written.
 */
function handle( int $level, string $message, string $file = '', int $line = 0 ): bool {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting,WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- reads the level only (an @-silenced call lowers it), as PHP's documentation for error handlers does.
	if ( ! ( error_reporting() & $level ) ) {
		return false;
	}
	list( $trace_id, $span_id ) = current_ids();
	if ( '' === $trace_id ) {
		return false;
	}
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- this plugin's purpose is the log line.
	error_log( with_ids( level_name( $level ) . ':  ' . $message . ' in ' . $file . ' on line ' . $line, $trace_id, $span_id ) );
	return true;
}

/**
 * Installs the handler when tracing is on.
 */
function register(): void {
	if ( 'true' !== strtolower( (string) getenv( 'OTEL_PHP_AUTOLOAD_ENABLED' ) ) ) {
		return;
	}
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the handler only adds the IDs to PHP's own log line.
	set_error_handler( __NAMESPACE__ . '\handle', E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING | E_USER_NOTICE | E_USER_DEPRECATED );
}

register();
