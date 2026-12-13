<?php

declare(strict_types=1);

namespace quark\network\mcpe\iris;

use Iris\Server as Listener;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\EntityEventBroadcaster;
use quark\network\mcpe\JwtUtils;
use quark\network\mcpe\PacketBroadcaster;
use quark\network\NetworkInterfaceStartException;
use quark\network\Transport;
use quark\Server;
use quark\utils\Filesystem;
use quark\YmlServerProperties as Yml;
use Symfony\Component\Filesystem\Path;
use function extension_loaded;
use function min;
use function openssl_pkey_get_details;
use function openssl_pkey_get_private;

final class IrisTransport implements Transport{
	public const NAME = "iris";

	public function __construct(private Server $server){}

	public function createInterfaces(
		PacketBroadcaster $packetBroadcaster,
		EntityEventBroadcaster $entityEventBroadcaster,
		TypeConverter $typeConverter
	) : array{
		if(!$this->server->isProxyOnly()){
			throw new NetworkInterfaceStartException("Iris requires network.proxy-only");
		}
		if(!extension_loaded("iris")){
			throw new NetworkInterfaceStartException("Iris requires ext-iris");
		}
		return [new IrisInterface($this->server, $packetBroadcaster, $entityEventBroadcaster, $typeConverter)];
	}

	/** @internal
	 * @return array{Listener, \OpenSSLAsymmetricKey}
	 */
	public static function listen(Server $server) : array{
		$config = $server->getConfigGroup();
		$path = static function(string $property) use ($server, $config) : string{
			$value = $config->getPropertyString($property, "");
			if($value === ""){
				throw new \InvalidArgumentException("$property is required");
			}
			return Path::makeAbsolute($value, $server->getDataPath());
		};
		$key = openssl_pkey_get_private(Filesystem::fileGetContents($path(Yml::TRANSPORT_IRIS_KEY_FILE)), "");
		if($key === false || (openssl_pkey_get_details($key)["ec"]["curve_name"] ?? null) !== JwtUtils::BEDROCK_SIGNING_KEY_CURVE_NAME){
			throw new \InvalidArgumentException("Expected a P-384 private key in transport.iris.key-file");
		}
		$capacity = min(65535, $server->getMaxPlayers() * 2 + 16);
		$listener = match($config->getPropertyString(Yml::TRANSPORT_IRIS_MODE, "")){
			"unix" => new Listener($path(Yml::TRANSPORT_IRIS_SOCKET), 0, $capacity),
			"tls" => new Listener(
				$server->getIp(), $server->getPort(), $capacity,
				Filesystem::fileGetContents($path(Yml::TRANSPORT_IRIS_CA_FILE)),
				Filesystem::fileGetContents($path(Yml::TRANSPORT_IRIS_CERT_FILE)),
				Filesystem::fileGetContents($path(Yml::TRANSPORT_IRIS_TLS_KEY_FILE)),
				$config->getPropertyString(Yml::TRANSPORT_IRIS_PROXY_SPKI, "")
			),
			default => throw new \InvalidArgumentException("Explicitly set transport.iris.mode to unix or tls")
		};
		return [$listener, $key];
	}
}
