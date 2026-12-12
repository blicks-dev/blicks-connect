<?php
/**
 * A stand-in for Blicks Kits' travel vertical: `store()` is what Blicks Connect reads to tell
 * whether Kits and a host plugin are active. Null, as Kits returns with no host plugin, means off.
 */

declare(strict_types=1);

namespace BlicksKits\Verticals\Travel;

final class Vertical {

	public static ?object $store = null;

	public static function store(): ?object {
		return self::$store;
	}
}
