<?php

namespace DeliciousBrains\WPMDB\Common\Compatibility;

/**
 * Manages the library compatibility classes.
 */
class LibraryCompatibilityManager {

	/**
	 * An internal list of library compatibility objects that get created.
	 *
	 * @var array
	 */
	private $compatibility_classes = [];

	/**
	 * Loads each library compatibility class and runs its constructor.
	 *
	 * @return void
	 */
	public function __construct() {
		// Load common library compatibility classes.
		$this->load_library_compatibility_classes(
			__DIR__ . '/Layers/Libraries/*.php',
			'DeliciousBrains\WPMDB\Common\Compatibility\Layers\Libraries\\'
		);

		// Load Pro-only library compatibility classes.
		$this->load_library_compatibility_classes(
			__DIR__ . '/../../Pro/Compatibility/Layers/Libraries/*.php',
			'DeliciousBrains\WPMDB\Pro\Compatibility\Layers\Libraries\\'
		);
	}

	/**
	 * Loads library compatibility classes from the specified path and using
	 * the specified namespace.
	 *
	 * Assumes a PSR-4-style directory and namespace structure where the directory
	 * path and namespace are related.
	 *
	 * @param string $path           The path to the files to load.
	 * @param string $base_namespace The base namespace for the classes. Should end with a backslash.
	 *
	 * @return void
	 */
	protected function load_library_compatibility_classes( $path, $base_namespace ) {
		$library_compatibility_files = glob( $path );

		if ( false === $library_compatibility_files ) {
			return;
		}

		// Remove "AbstractLibrary.php" from the list of files as it is the parent, abstract class.
		$library_compatibility_files = array_filter( $library_compatibility_files, function ( $file ) {
			return basename( $file ) !== 'AbstractLibrary.php';
		} );

		foreach ( $library_compatibility_files as $file ) {
			require_once $file;
			// Get the class name from the file name.
			$class_name = $base_namespace . basename( $file, '.php' );

			$this->compatibility_classes[ $class_name ] = new $class_name();
		}
	}
}
