<?php
/**
 * Makes the Compose test's certificates with PHP's OpenSSL functions: a test CA
 * (ca.crt), MariaDB's server certificate for the host name "mariadb" signed by it
 * (server.crt, server.key), and an unrelated CA (wrong-ca/ca.crt) that WordPress must
 * refuse. Test-only: the keys are readable by every user, so MariaDB (UID 999) can read
 * its key, and they live only in the Compose volume "certs".
 *
 * Usage: php make-certs.php <folder>
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- a command-line script outside WordPress.

if ( 'cli' !== PHP_SAPI || ! isset( $argv[1] ) ) {
	fwrite( STDERR, "usage: php make-certs.php <folder>\n" );
	exit( 64 );
}
$russetleaf_dir = rtrim( $argv[1], '/' );

// Once per volume: Compose reruns this service with every "run", and MariaDB keeps the
// certificate it started with.
if ( is_file( $russetleaf_dir . '/ca.crt' ) ) {
	echo "certificates already in {$russetleaf_dir}\n";
	exit( 0 );
}

/**
 * A new EC P-256 key.
 *
 * @return OpenSSLAsymmetricKey
 */
function russetleaf_key() {
	$key = openssl_pkey_new(
		array(
			'private_key_type' => OPENSSL_KEYTYPE_EC,
			'curve_name'       => 'prime256v1',
		)
	);
	if ( false === $key ) {
		throw new RuntimeException( 'openssl_pkey_new failed: ' . openssl_error_string() );
	}
	return $key;
}

/**
 * Writes the OpenSSL configuration for the extensions, and returns its path.
 *
 * @param string $dir The output folder.
 * @return string
 */
function russetleaf_openssl_config( $dir ) {
	$path = $dir . '/openssl.cnf';
	file_put_contents(
		$path,
		"[req]\ndistinguished_name = dn\n[dn]\n" .
		"[ca_ext]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = critical, keyCertSign, cRLSign\nsubjectKeyIdentifier = hash\n" .
		"[server_ext]\nbasicConstraints = critical, CA:FALSE\nkeyUsage = critical, digitalSignature\nextendedKeyUsage = serverAuth\nsubjectAltName = DNS:mariadb\n"
	);
	return $path;
}

/**
 * A self-signed CA certificate.
 *
 * @param OpenSSLAsymmetricKey $key    The CA's key.
 * @param string               $name   Its common name.
 * @param string               $config The OpenSSL configuration.
 * @return OpenSSLCertificate
 */
function russetleaf_ca( $key, $name, $config ) {
	$csr  = openssl_csr_new( array( 'commonName' => $name ), $key, array( 'config' => $config ) );
	$cert = openssl_csr_sign(
		$csr,
		null,
		$key,
		2,
		array(
			'config'          => $config,
			'x509_extensions' => 'ca_ext',
			'digest_alg'      => 'sha256',
		),
		random_int( 1, PHP_INT_MAX )
	);
	if ( false === $cert ) {
		throw new RuntimeException( 'signing the CA failed: ' . openssl_error_string() );
	}
	return $cert;
}

if ( ! is_dir( $russetleaf_dir . '/wrong-ca' ) && ! mkdir( $russetleaf_dir . '/wrong-ca', 0755, true ) ) {
	fwrite( STDERR, "cannot create {$russetleaf_dir}/wrong-ca\n" );
	exit( 1 );
}
$russetleaf_config = russetleaf_openssl_config( $russetleaf_dir );

$russetleaf_ca_key = russetleaf_key();
$russetleaf_ca     = russetleaf_ca( $russetleaf_ca_key, 'russetleaf compose test CA', $russetleaf_config );

$russetleaf_server_key  = russetleaf_key();
$russetleaf_server_csr  = openssl_csr_new( array( 'commonName' => 'mariadb' ), $russetleaf_server_key, array( 'config' => $russetleaf_config ) );
$russetleaf_server_cert = openssl_csr_sign(
	$russetleaf_server_csr,
	$russetleaf_ca,
	$russetleaf_ca_key,
	2,
	array(
		'config'          => $russetleaf_config,
		'x509_extensions' => 'server_ext',
		'digest_alg'      => 'sha256',
	),
	random_int( 1, PHP_INT_MAX )
);
if ( false === $russetleaf_server_cert ) {
	fwrite( STDERR, 'signing the server certificate failed: ' . openssl_error_string() . "\n" );
	exit( 1 );
}

$russetleaf_wrong_ca = russetleaf_ca( russetleaf_key(), 'russetleaf compose wrong CA', $russetleaf_config );

openssl_x509_export_to_file( $russetleaf_ca, $russetleaf_dir . '/ca.crt' );
openssl_x509_export_to_file( $russetleaf_server_cert, $russetleaf_dir . '/server.crt' );
openssl_pkey_export_to_file( $russetleaf_server_key, $russetleaf_dir . '/server.key', null, array( 'config' => $russetleaf_config ) );
openssl_x509_export_to_file( $russetleaf_wrong_ca, $russetleaf_dir . '/wrong-ca/ca.crt' );
foreach ( array( 'ca.crt', 'server.crt', 'server.key', 'wrong-ca/ca.crt' ) as $russetleaf_file ) {
	chmod( $russetleaf_dir . '/' . $russetleaf_file, 0644 );
}
unlink( $russetleaf_config );
echo "certificates written to {$russetleaf_dir}\n";
