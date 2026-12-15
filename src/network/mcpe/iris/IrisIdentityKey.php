<?php

declare(strict_types=1);

namespace quark\network\mcpe\iris;

use quark\network\mcpe\JwtUtils;
use quark\network\TransportIdentityException;
use quark\network\TransportIdentityKey;
use function hash_equals;
use function in_array;
use function openssl_sign;
use function openssl_verify;
use function pack;
use function strlen;
use function substr;
use const OPENSSL_ALGO_SHA384;

/**
 * @internal
 */
final class IrisIdentityKey implements TransportIdentityKey{
	private const P384_SPKI = "\x30\x76\x30\x10\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x05\x2b\x81\x04\x00\x22\x03\x62\x00";

	private function __construct(private string $key){}

	/**
	 * @param list<string> $trustedKeys
	 * @return array{?self, string}|null A probe gets a signed count and no game session.
	 */
	public static function authenticate(string $challenge, string $proof, array $trustedKeys, \OpenSSLAsymmetricKey $key, int $players) : ?array{
		if(strlen($challenge) !== 32 || strlen($proof) < 137 || strlen($proof) > 234){
			return null;
		}
		$probe = $proof[32] === "\x00";
		$offset = $probe ? 33 : 32;
		if($proof[$offset] !== "\x04"){
			return null;
		}
		$der = self::P384_SPKI . substr($proof, $offset, 97);
		if(!in_array($der, $trustedKeys, true)){
			return null;
		}
		$nonces = $challenge . substr($proof, 0, 32);
		$request = ($probe ? "Bifrost-Probe-v1" : "Bifrost-Iris-v1") . $nonces;
		if(openssl_verify($request, substr($proof, $offset + 97), JwtUtils::parseDerPublicKey($der), OPENSSL_ALGO_SHA384) !== 1){
			return null;
		}
		$count = $probe ? pack("N", $players) : "";
		$reply = ($probe ? "Quark-Probe-v1" : "Quark-Iris-v1") . $nonces . $count;
		if(!openssl_sign($reply, $signature, $key, OPENSSL_ALGO_SHA384)){
			throw new \RuntimeException("Failed to sign Iris handshake");
		}
		return [$probe ? null : new self($der), $count . $signature];
	}

	public function getKey() : string{
		return $this->key;
	}

	public function verify(string $clientPublicKey) : void{
		if(!hash_equals($this->key, $clientPublicKey)){
			throw new TransportIdentityException("Login key does not match the Iris proxy");
		}
	}
}
