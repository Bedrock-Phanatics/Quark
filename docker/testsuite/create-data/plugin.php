<?php

/**
 * @name data-test
 * @version 1.0.0
 * @api 6.0.0
 * @main DataTest
 * @author Quark Team
 */

class DataTest extends \quark\plugin\PluginBase {
	public function onLoad() : void {
		$this->saveDefaultConfig();
		if($this->getConfig()->get("setting") !== "preserved" || $this->getConfig()->get("ready") !== false){
			throw new \RuntimeException("Failed to recover existing plugin config");
		}
	}

	public function onEnable() : void {
		if(file_put_contents($this->getDataFolder() . "/create-data", "successful") !== strlen("successful")){
			throw new \RuntimeException("Failed to create plugin data");
		}
		$this->getConfig()->set("ready", true);
		$this->saveConfig();
		$this->reloadConfig();
		if($this->getConfig()->get("ready") !== true){
			throw new \RuntimeException("Failed to reload plugin config");
		}
		$this->getLogger()->notice("Test passed: create-data was written");
	}
}
