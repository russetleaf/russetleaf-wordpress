<?php
/**
 * SMTP to Amazon SES (Phase 1 step 5.1, spec decision 3): WordPress's mail sent through
 * the SES SMTP endpoint with STARTTLS, the credentials read from mounted files.
 *
 * Settings (environment variables; each *_FILE names a file, as in wp-config.php):
 *   WORDPRESS_SMTP_HOST            the endpoint (email-smtp.us-east-1.amazonaws.com); unset turns
 *                                  the plugin off, so PHP's mail() is used, as in the
 *                                  Compose test
 *   WORDPRESS_SMTP_PORT            587 by default (STARTTLS)
 *   WORDPRESS_SMTP_USER_FILE       the SMTP user name (the IAM user's access key ID)
 *   WORDPRESS_SMTP_PASSWORD_FILE   the SMTP password derived from its secret key
 *   WORDPRESS_MAIL_FROM            the sender address; WordPress's default when unset
 *   WORDPRESS_MAIL_FROM_NAME       the sender name; WordPress's default when unset
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\SmtpSes;

defined( 'ABSPATH' ) || exit;

/**
 * The settings from the environment, or null when the plugin is off.
 *
 * @param callable(string, mixed): mixed $lookup The lookup (getenv_docker).
 * @return array{host: string, port: int, user: string, password: string}|null
 */
function settings( callable $lookup ): ?array {
	$host = (string) $lookup( 'WORDPRESS_SMTP_HOST', '' );
	if ( '' === $host ) {
		return null;
	}
	return array(
		'host'     => $host,
		'port'     => (int) $lookup( 'WORDPRESS_SMTP_PORT', '587' ),
		'user'     => (string) $lookup( 'WORDPRESS_SMTP_USER', '' ),
		'password' => (string) $lookup( 'WORDPRESS_SMTP_PASSWORD', '' ),
	);
}

/**
 * Points PHPMailer at the SMTP endpoint, with authentication and STARTTLS required.
 * PHPMailer checks the server's certificate by default; nothing here turns that off.
 *
 * @param \PHPMailer\PHPMailer\PHPMailer                                 $mailer   The PHPMailer instance.
 * @param array{host: string, port: int, user: string, password: string} $settings The settings.
 */
function configure( $mailer, array $settings ): void {
	$mailer->isSMTP();
	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own property names.
	$mailer->Host        = $settings['host'];
	$mailer->Port        = $settings['port'];
	$mailer->SMTPAuth    = true;
	$mailer->Username    = $settings['user'];
	$mailer->Password    = $settings['password'];
	$mailer->SMTPSecure  = 'tls';
	$mailer->SMTPAutoTLS = true;
	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
}

/**
 * Configures each new PHPMailer (the phpmailer_init action, which fires after PHPMailer is
 * initialized).
 *
 * @param \PHPMailer\PHPMailer\PHPMailer $mailer The PHPMailer instance.
 */
function on_phpmailer_init( $mailer ): void {
	$settings = settings( 'getenv_docker' );
	if ( null !== $settings ) {
		configure( $mailer, $settings );
	}
}

/**
 * The sender address, when set.
 *
 * @param string $from WordPress's default.
 * @return string
 */
function mail_from( string $from ): string {
	$value = getenv( 'WORDPRESS_MAIL_FROM' );
	return ( false !== $value && '' !== $value ) ? $value : $from;
}

/**
 * The sender name, when set.
 *
 * @param string $name WordPress's default.
 * @return string
 */
function mail_from_name( string $name ): string {
	$value = getenv( 'WORDPRESS_MAIL_FROM_NAME' );
	return ( false !== $value && '' !== $value ) ? $value : $name;
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_action( 'phpmailer_init', __NAMESPACE__ . '\on_phpmailer_init' );
	add_filter( 'wp_mail_from', __NAMESPACE__ . '\mail_from' );
	add_filter( 'wp_mail_from_name', __NAMESPACE__ . '\mail_from_name' );
}

register();
