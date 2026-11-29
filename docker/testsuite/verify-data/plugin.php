<?php

/**
 * @name data-test
 * @version 1.0.0
 * @api 6.0.0
 * @main DataTest
 * @author Quark Team
 */

class DataTest extends \quark\plugin\PluginBase {
	public function onEnable() : void {
		$data = file_get_contents($this->getDataFolder() . "/create-data");
		if($data !== "successful") {
			$this->getLogger()->critical("create-data is not successful");
			exit(1);
		}
		if($this->getConfig()->get("ready") !== true || $this->getConfig()->get("setting") !== "preserved"){
			throw new \RuntimeException("Failed to load plugin config");
		}
		$this->getLogger()->notice("Test passed: create-data is successful");
	}
}
