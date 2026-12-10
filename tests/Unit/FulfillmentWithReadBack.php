<?php

namespace Kunaki\Tests\Unit;

use Kunaki_Order_Fulfillment;

/**
 * Kunaki_Order_Fulfillment, with its read-back of a save answered by the test.
 *
 * After a save that must not be lost, the plugin reads the order back from the
 * database (saved_as()), because WooCommerce doesn't report a write $wpdb
 * failed. Many tests build their order with strict mocks that can't be read
 * back, so they say their saves land; others say which writes were lost. With
 * neither, the real read-back runs.
 */
class FulfillmentWithReadBack extends Kunaki_Order_Fulfillment {

	/** @var callable|null Answers saved_as( $order_id, $expected ); null reads the order back for real. */
	public static $read_back = null;

	/** @var array[] The keys and values each read-back asked for, in order. */
	public static $asked = array();

	protected static function saved_as( $order_id, array $expected ) {
		static::$asked[] = $expected;
		if ( null === static::$read_back ) {
			return parent::saved_as( $order_id, $expected );
		}
		return (bool) call_user_func( static::$read_back, $order_id, $expected );
	}
}
