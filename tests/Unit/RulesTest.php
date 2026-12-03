<?php
/**
 * OAuth rules: PKCE, redirect addresses, tokens.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\OAuth\Rules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase {

	/** RFC 7636 appendix B. */
	public function test_pkce_matches_the_rfc_example(): void {
		$this->assertTrue( Rules::pkceMatches( 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM' ) );
	}

	public function test_pkce_rejects_a_wrong_verifier(): void {
		$this->assertFalse( Rules::pkceMatches( str_repeat( 'a', 43 ), 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM' ) );
	}

	public function test_pkce_rejects_plain_and_short_verifiers(): void {
		$challenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

		$this->assertFalse( Rules::pkceMatches( $challenge, $challenge ), 'plain: verifier equal to challenge' );
		$this->assertFalse( Rules::pkceMatches( 'short', Rules::base64url( hash( 'sha256', 'short', true ) ) ) );
		$this->assertFalse( Rules::pkceMatches( str_repeat( 'a', 43 ), '' ) );
	}

	public function test_challenge_shape(): void {
		$this->assertTrue( Rules::isChallenge( 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM' ) );
		$this->assertFalse( Rules::isChallenge( 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM=' ) );
		$this->assertFalse( Rules::isChallenge( 'abc' ) );
	}

	/** @return array<string, array{string, bool}> */
	public static function redirects(): array {
		return [
			'https'                => [ 'https://app.example.com/callback', true ],
			'loopback ip'          => [ 'http://127.0.0.1:33418/callback', true ],
			'loopback ipv6'        => [ 'http://[::1]:8080/cb', true ],
			'localhost'            => [ 'http://localhost:6274/oauth/callback', true ],
			'app scheme'           => [ 'cursor://anysphere.cursor-retrieval/oauth/callback', true ],
			'http remote'          => [ 'http://evil.example.com/cb', false ],
			'javascript'           => [ 'javascript:alert(1)', false ],
			'data'                 => [ 'data:text/html,hi', false ],
			'fragment'             => [ 'https://app.example.com/cb#x', false ],
			'userinfo'             => [ 'https://user:pass@app.example.com/cb', false ],
			'whitespace'           => [ "https://app.example.com/cb\r\nX: y", false ],
			'https without host'   => [ 'https:///cb', false ],
			'no scheme'            => [ '/callback', false ],
		];
	}

	#[DataProvider( 'redirects' )]
	public function test_redirect_uri_rules( string $uri, bool $ok ): void {
		$this->assertSame( $ok, Rules::isRedirectUri( $uri ) );
	}

	public function test_redirect_matches_exactly(): void {
		$registered = [ 'https://app.example.com/callback' ];

		$this->assertTrue( Rules::redirectMatches( 'https://app.example.com/callback', $registered ) );
		$this->assertFalse( Rules::redirectMatches( 'https://app.example.com/callback/', $registered ) );
		$this->assertFalse( Rules::redirectMatches( 'https://app.example.com/callback?x=1', $registered ) );
		$this->assertFalse( Rules::redirectMatches( 'https://app.example.com:8443/callback', $registered ) );
	}

	public function test_loopback_may_change_port_but_nothing_else(): void {
		$registered = [ 'http://127.0.0.1:5000/callback' ];

		$this->assertTrue( Rules::redirectMatches( 'http://127.0.0.1:61234/callback', $registered ) );
		$this->assertTrue( Rules::redirectMatches( 'http://127.0.0.1/callback', $registered ) );
		$this->assertFalse( Rules::redirectMatches( 'http://127.0.0.1:61234/other', $registered ) );
		$this->assertFalse( Rules::redirectMatches( 'http://localhost:5000/callback', $registered ) );
		$this->assertFalse( Rules::redirectMatches( 'https://127.0.0.1:5000/callback', $registered ) );
	}

	public function test_tokens_are_random_and_url_safe(): void {
		$a = Rules::token();
		$b = Rules::token();

		$this->assertNotSame( $a, $b );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9\-_]{43}$/', $a );
		$this->assertSame( hash( 'sha256', $a ), Rules::hash( $a ) );
	}
}
