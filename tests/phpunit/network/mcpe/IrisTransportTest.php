<?php

declare(strict_types=1);

namespace quark\network\mcpe;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\NetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestNetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use quark\network\mcpe\compression\NativeCompressor;
use quark\network\mcpe\handler\SessionStartPacketHandler;
use quark\network\mcpe\iris\IrisIdentityKey;
use quark\network\TransportIdentityException;
use function array_fill;
use function array_slice;
use function base64_decode;
use function explode;
use function implode;
use function iterator_to_array;
use function openssl_pkey_get_details;
use function openssl_pkey_new;
use function openssl_sign;
use function openssl_verify;
use function random_bytes;
use function str_repeat;
use function substr;
use const OPENSSL_ALGO_SHA384;
use const OPENSSL_KEYTYPE_EC;

final class IrisTransportTest extends TestCase{
	public function testMutualAuthenticationAndProbeSeparation() : void{
		$options = ["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => JwtUtils::BEDROCK_SIGNING_KEY_CURVE_NAME];
		$proxy = openssl_pkey_new($options);
		$backend = openssl_pkey_new($options);
		self::assertNotFalse($proxy);
		self::assertNotFalse($backend);
		$details = openssl_pkey_get_details($proxy);
		$server = openssl_pkey_get_details($backend);
		self::assertNotFalse($details);
		self::assertNotFalse($server);
		$der = base64_decode(implode("", array_slice(explode("\n", $details["key"], 64), 1, -2)), true);
		self::assertNotFalse($der);
		$sec1 = substr($der, -97);
		$q = random_bytes(32);
		$b = random_bytes(32);
		self::assertTrue(openssl_sign("Bifrost-Iris-v1" . $q . $b, $sig, $proxy, OPENSSL_ALGO_SHA384));
		$proof = $b . $sec1 . $sig;
		$result = IrisIdentityKey::authenticate($q, $proof, [$der], $backend, 42);
		self::assertNotNull($result);
		[$identity, $reply] = $result;
		self::assertNotNull($identity);
		$identity->verify($der);
		self::assertSame(1, openssl_verify("Quark-Iris-v1" . $q . $b, $reply, $server["key"], OPENSSL_ALGO_SHA384));
		foreach(["", substr($proof, 0, -1), $proof . "\0", $b . "\0" . $sec1 . $sig] as $bad){
			self::assertNull(IrisIdentityKey::authenticate($q, $bad, [$der], $backend, 42));
		}
		self::assertNull(IrisIdentityKey::authenticate(random_bytes(32), $proof, [$der], $backend, 42));
		self::assertNull(IrisIdentityKey::authenticate($q, $proof, [], $backend, 42));
		self::assertTrue(openssl_sign("Bifrost-Probe-v1" . $q . $b, $sig, $proxy, OPENSSL_ALGO_SHA384));
		$probe = IrisIdentityKey::authenticate($q, $b . "\0" . $sec1 . $sig, [$der], $backend, 42);
		self::assertNotNull($probe);
		self::assertNull($probe[0]);
		self::assertSame("\0\0\0\x2a", substr($probe[1], 0, 4));
		self::assertSame(1, openssl_verify("Quark-Probe-v1" . $q . $b . "\0\0\0\x2a", substr($probe[1], 4), $server["key"], OPENSSL_ALGO_SHA384));
		$this->expectException(TransportIdentityException::class);
		$identity->verify($server["key"]);
	}

	public function testLargeBatchesSplitOnPacketBoundaries() : void{
		$split = new \ReflectionMethod(NetworkSession::class, "uncompressedFrames");
		$first = array_fill(0, 1024, "a");
		$second = [str_repeat("b", 1024 * 1024)];
		$third = [str_repeat("c", 1024 * 1024), "d"];
		$frames = $split->invoke(null, [...$first, ...$second, ...$third]);
		self::assertInstanceOf(\Generator::class, $frames);
		self::assertSame([
			["\xff" . NetworkSession::encodeBatch($first), false],
			["\xff" . NetworkSession::encodeBatch($second), false],
			["\xff" . NetworkSession::encodeBatch($third), true],
		], iterator_to_array($frames));
	}

	public function testUncompressedNetworkSettings() : void{
		$session = $this->createMock(NetworkSession::class);
		$session->method("getCompressor")->willReturn(new NativeCompressor(CompressionAlgorithm::NONE));
		$session->expects(self::once())->method("sendDataPacketGroup")->with(self::callback(
			static fn(array $packets) : bool => $packets[0] instanceof NetworkSettingsPacket &&
				$packets[0]->getCompressionAlgorithm() === CompressionAlgorithm::NONE &&
				$packets[0]->getCompressionThreshold() === NetworkSettingsPacket::COMPRESS_NOTHING
		))->willReturn(true);
		$handler = new SessionStartPacketHandler($session, static function() : void{});
		self::assertTrue($handler->handleRequestNetworkSettings(RequestNetworkSettingsPacket::create(ProtocolInfo::CURRENT_PROTOCOL)));
	}
}
