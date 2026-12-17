<?php

namespace DeliciousBrains\WPMDB\Common\Compatibility\Layers\Libraries;

abstract class AbstractLibrary {
	/**
	 * Constructor - initialise the compatibility.
	 *
	 * @return void
	 */
	public function __construct() {
		$this->init();
	}

	/**
	 * Initialise the compatibility.
	 *
	 * @return void
	 */
	abstract public function init();
}
