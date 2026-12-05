<?php

declare(strict_types=1);

namespace quark\network\mcpe;

use PHPUnit\Framework\TestCase;
use function array_slice;
use function base64_decode;
use function explode;
use function implode;
use function openssl_pkey_get_details;
use function openssl_pkey_new;
use function str_repeat;
use const OPENSSL_KEYTYPE_EC;

final class JwtUtilsTest extends TestCase{

	private static function derPublicKey(string $curve) : string{
		$key = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => $curve]);
		self::assertNotFalse($key);
		$details = openssl_pkey_get_details($key);
		self::assertNotFalse($details);
		$pem = explode("\n", $details["key"], 64);
		$der = base64_decode(implode("", array_slice($pem, 1, -2)), true);
		self::assertNotFalse($der);
		return $der;
	}

	public function testZeroSignaturePartIsAnInvalidSignature() : void{
		$header = JwtUtils::b64UrlEncode('{"alg":"ES384"}');
		$body = JwtUtils::b64UrlEncode('{}');
		$signature = JwtUtils::b64UrlEncode(str_repeat("\x00", 48) . str_repeat("\x01", 48));
		self::assertFalse(JwtUtils::verify("$header.$body.$signature", self::derPublicKey("secp384r1"), true));
	}

	public function testKeysOnOtherCurvesAreRejected() : void{
		$header = JwtUtils::b64UrlEncode('{"alg":"ES384"}');
		$body = JwtUtils::b64UrlEncode('{}');
		$signature = JwtUtils::b64UrlEncode(str_repeat("\x01", 96));
		$this->expectException(JwtException::class);
		JwtUtils::verify("$header.$body.$signature", self::derPublicKey("prime256v1"), true);
	}
}
