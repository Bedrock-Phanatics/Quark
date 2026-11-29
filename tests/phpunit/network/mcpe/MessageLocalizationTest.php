<?php

/*
 *
 *   ___  _   _   _    ____  _  __
 *  / _ \| | | | / \  |  _ \| |/ /
 * | | | | | | |/ _ \ | |_) | ' /
 * | |_| | |_| / ___ \|  _ <| . \
 *  \__\_|\___/_/   \_\_| \_\_|\_\
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author Quark Team
 * @link https://github.com/Bedrock-Phanatics/Quark
 *
 *
 */

declare(strict_types=1);

namespace quark\network\mcpe;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pocketmine\network\mcpe\protocol\TextPacket;
use quark\command\TestCommandSender;
use quark\lang\KnownTranslationFactory;
use quark\lang\Language;
use quark\lang\Translatable;
use quark\network\mcpe\protocol\EncodedPacket;
use quark\player\Player;
use quark\Server;
use ReflectionProperty;
use function chr;
use function substr;

final class MessageLocalizationTest extends TestCase{
	/** @return iterable<string, array{Translatable|string, bool, bool, int, bool, string, list<string>}> */
	public static function messages() : iterable{
		$whitelist = KnownTranslationFactory::commands_whitelist_enabled();
		yield "whitelist" => [$whitelist, false, false, TextPacket::TYPE_RAW, false, "Turned on the whitelist", []];
		yield "another server-only command" => [
			KnownTranslationFactory::commands_time_query("42"), false, false,
			TextPacket::TYPE_RAW, false, "Time is 42", []
		];
		yield "incompatible client template" => [
			KnownTranslationFactory::commands_enchant_noItem(), false, false,
			TextPacket::TYPE_RAW, false, "The target does not hold an item", []
		];
		yield "embedded server key" => [
			KnownTranslationFactory::commands_whitelist_add_success("Alex")->prefix("§a"), false, false,
			TextPacket::TYPE_RAW, false, "§aAdded Alex to the whitelist", []
		];
		yield "direct client key" => [
			KnownTranslationFactory::chat_type_text("Alex", "Hi"), false, false,
			TextPacket::TYPE_TRANSLATION, true, "chat.type.text", ["Alex", "Hi"]
		];
		yield "nested server translation with localized wrapper" => [
			KnownTranslationFactory::chat_type_admin("Alex", $whitelist)->prefix("§7"), false, false,
			TextPacket::TYPE_TRANSLATION, true, "§7%chat.type.admin", ["Alex", "Turned on the whitelist"]
		];
		yield "embedded client and server keys" => [
			new Translatable("%commands.whitelist.enabled: %chat.type.text", ["Alex", "Hi", "unused"]), false, false,
			TextPacket::TYPE_TRANSLATION, true, "Turned on the whitelist: %chat.type.text", ["Alex", "Hi"]
		];
		yield "resource-pack key" => [
			new Translatable("custom.pack.message", ["first" => "Alex"]), false, false,
			TextPacket::TYPE_TRANSLATION, true, "custom.pack.message", ["Alex"]
		];
		yield "forced language" => [
			KnownTranslationFactory::chat_type_text("Alex", "Hi"), true, false,
			TextPacket::TYPE_RAW, false, "<Alex> Hi", []
		];
		yield "server-rendered jukebox" => [$whitelist, false, true, TextPacket::TYPE_JUKEBOX_POPUP, false, "Turned on the whitelist", []];
		yield "forced jukebox language" => [
			KnownTranslationFactory::chat_type_text("Alex", "Hi"), true, true,
			TextPacket::TYPE_JUKEBOX_POPUP, false, "<Alex> Hi", []
		];
		yield "client jukebox key" => ["record.nowPlaying", false, true, TextPacket::TYPE_JUKEBOX_POPUP, true, "record.nowPlaying", []];
	}

	/**
	 * @param list<string> $parameters
	 */
	#[DataProvider("messages")]
	public function testOutgoingText(Translatable|string $message, bool $forceLanguage, bool $jukebox, int $type, bool $localize, string $text, array $parameters) : void{
		$player = TestCommandSender::closedPlayer($this->createStub(Player::class));
		$player->method("getLanguage")->willReturn(new Language("eng"));
		$server = $this->createStub(Server::class);
		$server->method("isLanguageForced")->willReturn($forceLanguage);
		$session = $this->createPartialMock(NetworkSession::class, ["sendDataPacket"]);
		(new ReflectionProperty(NetworkSession::class, "player"))->setValue($session, $player);
		(new ReflectionProperty(NetworkSession::class, "server"))->setValue($session, $server);
		$session->expects(self::once())->method("sendDataPacket")->willReturnCallback(
			static function(TextPacket $packet) use ($type, $localize, $text, $parameters) : bool{
				$bytes = EncodedPacket::encode($packet);
				self::assertSame("\x09" . ($localize ? "\x01" : "\x00") . ($type === TextPacket::TYPE_RAW ? "\x00" : "\x02") . chr($type), substr($bytes, 0, 4));
				$decoded = new TextPacket();
				$decoded->decode(new ByteBufferReader($bytes));
				self::assertSame($type, $decoded->type);
				self::assertSame($localize, $decoded->needsTranslation);
				self::assertSame($text, $decoded->message);
				self::assertSame($parameters, $decoded->parameters);
				return true;
			}
		);

		if($jukebox){
			$session->onJukeboxPopup($message);
		}else{
			$session->onChatMessage($message);
		}
	}
}
