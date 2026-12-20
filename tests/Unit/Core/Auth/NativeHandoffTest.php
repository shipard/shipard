<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Auth\NativeHandoff;

class NativeHandoffTest extends TestCase
{
	/** Vektor z RFC 7636, příloha B. */
	private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
	private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

	public function testChallengeMatchesTheRfcVector(): void
	{
		$this->assertSame(self::CHALLENGE, NativeHandoff::challengeOf(self::VERIFIER));
		$this->assertTrue(NativeHandoff::isValidChallenge(self::CHALLENGE));
		$this->assertTrue(NativeHandoff::matches(self::CHALLENGE, self::VERIFIER));
	}

	public static function invalidChallenges(): array
	{
		return [
			'prázdná'       => [''],
			'42 znaků'      => [substr(self::CHALLENGE, 1)],
			'44 znaků'      => [self::CHALLENGE . 'A'],
			'zarovnání'     => [substr(self::CHALLENGE, 0, 42) . '='],
			'plus'          => [substr(self::CHALLENGE, 0, 42) . '+'],
			'lomítko'       => [substr(self::CHALLENGE, 0, 42) . '/'],
			'konec řádku'   => [substr(self::CHALLENGE, 0, 42) . "\n"],
			'43 + konec řádku' => [self::CHALLENGE . "\n"],
			'hex otisk'     => [hash('sha256', self::VERIFIER)],
		];
	}

	#[DataProvider('invalidChallenges')]
	public function testChallengeOfAnotherShapeIsInvalid(string $value): void
	{
		$this->assertFalse(NativeHandoff::isValidChallenge($value));
	}

	public static function foreignVerifiers(): array
	{
		return [
			'null'           => [null],
			'prázdný'        => [''],
			'jiný verifier'  => [str_repeat('a', 43)],
			'výzva'          => [self::CHALLENGE],
			'krátký'         => [substr(self::VERIFIER, 1)],
			'delší než 128'  => [str_repeat('a', 129)],
			'konec řádku'    => [self::VERIFIER . "\n"],
			'pole'           => [[self::VERIFIER]],
			'číslo'          => [42],
		];
	}

	#[DataProvider('foreignVerifiers')]
	public function testOnlyTheVerifierOfTheChallengeMatches(mixed $verifier): void
	{
		$this->assertFalse(NativeHandoff::matches(self::CHALLENGE, $verifier));
	}

	public function testLongVerifierMatchesItsOwnChallenge(): void
	{
		$verifier = str_repeat('Az09-_', 21) . 'ab';

		$this->assertSame(128, strlen($verifier));
		$this->assertTrue(NativeHandoff::matches(NativeHandoff::challengeOf($verifier), $verifier));
	}

	public function testCallbackAddressesUseTheFixedScheme(): void
	{
		$this->assertSame('shipard', NativeHandoff::CALLBACK_SCHEME);
		$this->assertSame('shipard://auth?login=oidc&code=Zk3v_T8-q', NativeHandoff::successUrl('Zk3v_T8-q'));
		$this->assertSame(
			'shipard://auth?login=oidc&code=Zk3v&op_auth=txn-1',
			NativeHandoff::successUrl('Zk3v', '?op_auth=txn-1'),
		);
		$this->assertSame('shipard://auth?login_error=oidc_denied', NativeHandoff::errorUrl('oidc_denied'));
		// Kód chyby jde do adresy zakódovaný — nic za něj nejde připojit.
		$this->assertSame('shipard://auth?login_error=a%26b%3Dc', NativeHandoff::errorUrl('a&b=c'));
	}
}
