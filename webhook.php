<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

//set this in your wp-config.php for debugging
//define( 'PMPRO_CCBILL_DEBUG', true );

global $wpdb, $gateway_environment, $logstr;

$logstr = ''; //will put debug info here and write to ccbill-webhook.txt

if ( ! function_exists( 'pmpro_getParam' ) ){
	return;
}

$event_type = pmpro_getParam('eventType', 'REQUEST');

$response = array();

foreach ( $_REQUEST as $key => $value ) {
	$response[ $key ] = sanitize_text_field( $value );
}

// Make sure that the response matches the account number saved to ensure it's for the same account/subscription.
$stored_account_number = trim( (string) get_option( 'pmpro_ccbill_account_number' ) );
$received_account_number = trim( (string) $response['clientAccnum'] );

if ( empty( $received_account_number ) || $received_account_number !== $stored_account_number ) {
	pmpro_ccbill_webhook_log( sprintf(
		"There was an error processing your CCBill webhook. Account number doesn't match the one on record. Received: '%s', Expected: '%s'.",
		$received_account_number,
		$stored_account_number
	) );
	pmpro_ccbill_Exit();
}

// CCBill doesn't sign webhooks, so make sure that this request really came from CCBill before processing it.
$verification_error = pmpro_ccbill_verify_webhook_source( $event_type, $response );
if ( ! empty( $verification_error ) ) {
	pmpro_ccbill_webhook_log( $verification_error );
	pmpro_ccbill_Exit();
}

// Full reference of event types and responses:
// https://ccbill.com/doc/webhooks-overview
switch ( $event_type ) {

	case 'NewSaleSuccess':
		$order_id = sanitize_text_field( $response['X-pmpro_orderid'] );
		$morder = new MemberOrder( $order_id );

		pmpro_ccbill_webhook_log( sprintf( 'NewSaleSuccess received. X-pmpro_orderid: %s, Loaded order ID: %s, Loaded order user_id: %s', $order_id, $morder->id, $morder->user_id ) );

		if ( empty( $morder->id ) ) {
			pmpro_ccbill_webhook_log( sprintf( 'Order %s could not be found. Skipping.', $order_id ) );
			pmpro_ccbill_Exit();
		}

		// Only complete orders that are still waiting for payment. CCBill can resend NewSaleSuccess, and completing
		// the checkout again would cancel the member's new subscription at CCBill as a "previous" subscription.
		if ( ! in_array( $morder->status, array( 'token', 'pending' ), true ) ) {
			pmpro_ccbill_webhook_log( sprintf( 'Order #%s has already been processed (status: %s). Skipping duplicate NewSaleSuccess for subscription %s.', $morder->id, $morder->status, isset( $response['subscriptionId'] ) ? $response['subscriptionId'] : '(not set)' ) );
			pmpro_ccbill_Exit();
		}

		// Only complete the order if the sale's prices match it.
		$amount_error = pmpro_ccbill_check_sale_amounts( $morder, $response );
		if ( ! empty( $amount_error ) ) {
			pmpro_ccbill_webhook_log( sprintf( 'Order #%s was not completed. %s', $morder->id, $amount_error ) );

			$note = sprintf(
				/* translators: 1: CCBill subscription ID, 2: CCBill transaction ID, 3: what didn't match. */
				__( 'CCBill sale %1$s (transaction %2$s) did not match this order, so the membership level was not given. %3$s Check this sale in CCBill.', 'pmpro-ccbill' ),
				isset( $response['subscriptionId'] ) ? $response['subscriptionId'] : '',
				isset( $response['transactionId'] ) ? $response['transactionId'] : '',
				$amount_error
			);
			if ( method_exists( $morder, 'add_order_note' ) ) {
				$morder->add_order_note( $note );
			} else {
				$morder->notes = trim( $morder->notes . "\n" . $note );
			}
			$morder->status = 'review';
			$morder->saveOrder();

			pmpro_ccbill_Exit();
		}

		// Let's save the order data that may be needed. Ensure that there is a recurring amount passed in, sandbox passes this even for one-time payments.
		if ( ! empty( $response['subscriptionId'] ) && (  isset( $response['subscriptionRecurringPrice'] ) && intval( $response['subscriptionRecurringPrice'] ) > 0 ) ) {
			$morder->subscription_transaction_id = sanitize_text_field( $response['subscriptionId'] );
		}

		if ( ! empty( $response['transactionId'] ) ) {
			$morder->payment_transaction_id = sanitize_text_field( $response['transactionId'] );
		}

		$morder->saveOrder();

		// Remember the CCBill subscription ID even for one-time payments so that it can't be reused for another order.
		if ( ! empty( $morder->id ) && ! empty( $response['subscriptionId'] ) ) {
			update_pmpro_membership_order_meta( $morder->id, 'ccbill_subscription_id', $response['subscriptionId'] );
		}

		//run the function to complete checkout
		if ( pmpro_ccbill_ChangeMembershipLevel( $morder, $response ) ) {
			//Log the event
			pmpro_ccbill_webhook_log( sprintf( __( "Checkout processed (%s) success!", 'pmpro_ccbill'), $morder->code ) );
		} else {
			// Named fields for a quick diagnosis; pmpro_ccbill_Exit() already dumps the full $_REQUEST below.
			pmpro_ccbill_webhook_log( sprintf(
				'Checkout FAILED to assign a membership level. Order ID: %s, code: %s, user_id: %s, membership_id: %s, X-pmpro_levelid: %s.',
				$morder->id,
				$morder->code,
				$morder->user_id,
				$morder->membership_id,
				isset( $response['X-pmpro_levelid'] ) ? $response['X-pmpro_levelid'] : '(not set)'
			) );
		}

		pmpro_ccbill_Exit();

	break;

	case 'Expiration':
	case 'Cancellation':
		
		$subscription_id = sanitize_text_field( $response['subscriptionId'] );

		// Use the site's configured environment so sandbox subscriptions can be found too, matching how renewals are handled.
		pmpro_ccbill_webhook_log( pmpro_handle_subscription_cancellation_at_gateway( $subscription_id, 'ccbill', get_option( 'pmpro_gateway_environment' ) ) );
		pmpro_ccbill_Exit();
	break;

	case 'RenewalSuccess':
		$status = 'success';
		pmpro_ccbill_AddRenewal( $response, $status );
		pmpro_ccbill_Exit();

		break;

	case 'RenewalFailure':
		$status     = 'error';
		pmpro_ccbill_AddRenewal( $response, $status );
		pmpro_ccbill_Exit();

		break;

	default:
		do_action('pmpro_ccbill_other_webhook_events', $event_type);
		pmpro_ccbill_Exit();

	break;
}

/**
 * Make sure that a webhook request came from CCBill.
 *
 * Requests sent directly from CCBill's webhook IP addresses are accepted.
 *
 * Requests that a proxy or CDN forwarded from a CCBill IP address (see pmpro_ccbill_get_webhook_forwarded_ip())
 * must also be confirmed through DataLink, since a forwarded IP address is only as trustworthy as the proxy.
 *
 * Other requests are only accepted for events that DataLink can confirm. NewSaleSuccess and RenewalFailure
 * can't be confirmed through DataLink: it doesn't show what was paid for a subscription, which order it was for,
 * or that a renewal failed.
 *
 * @since 1.2
 *
 * @param string $event_type The webhook event type.
 * @param array  $response   The sanitized webhook postback data.
 * @return string An error message if the request could not be verified, or an empty string if it was.
 */
function pmpro_ccbill_verify_webhook_source( $event_type, $response ) {
	global $wpdb;

	// Forwarding headers can be set by anyone, so the address that the request came from is checked first.
	$remote_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	if ( pmpro_ccbill_is_ccbill_ip( $remote_ip ) ) {
		return '';
	}

	$forwarded_ip = pmpro_ccbill_get_webhook_forwarded_ip( $remote_ip );
	$via_proxy    = pmpro_ccbill_is_ccbill_ip( $forwarded_ip );

	if ( ! $via_proxy && in_array( $event_type, array( 'NewSaleSuccess', 'RenewalFailure' ), true ) ) {
		return sprintf( 'Webhook rejected. The %s request came from %s, which is not a CCBill IP address. This event is only accepted from CCBill\'s IP addresses.', $event_type, $remote_ip );
	}

	// Confirm the subscription through DataLink.
	if ( $via_proxy ) {
		$error_prefix = sprintf( 'Webhook rejected. The request was forwarded by %s from CCBill IP address %s, but could not be confirmed through DataLink.', $remote_ip, $forwarded_ip );
	} else {
		$error_prefix = sprintf( 'Webhook rejected. The request came from %s, which is not a CCBill IP address, and could not be confirmed through DataLink.', $remote_ip );
	}
	$subscription_id = isset( $response['subscriptionId'] ) ? $response['subscriptionId'] : '';

	if ( empty( get_option( 'pmpro_ccbill_datalink_username' ) ) || empty( get_option( 'pmpro_ccbill_datalink_password' ) ) ) {
		return $error_prefix . ' DataLink credentials are not set.';
	}

	if ( empty( $subscription_id ) ) {
		return $error_prefix . ' No subscriptionId was sent.';
	}

	$data = PMProGateway_CCBill::get_datalink_subscription_status( $subscription_id );
	if ( is_wp_error( $data ) ) {
		return $error_prefix . ' ' . $data->get_error_message();
	}

	// get_datalink_subscription_status() returns a WP_Error for DataLink error codes, so this only catches a response without a status.
	if ( ! isset( $data['subscriptionStatus'] ) ) {
		return sprintf( '%s Subscription %s was not found for this CCBill account.', $error_prefix, $subscription_id );
	}

	if ( 'NewSaleSuccess' === $event_type ) {
		// Only requests forwarded from a CCBill IP address get here.
		// The sale must not have been voided, refunded or charged back.
		foreach ( array( 'voidsIssued', 'refundsIssued', 'chargebacksIssued' ) as $key ) {
			if ( ! isset( $data[ $key ] ) || 0 !== intval( $data[ $key ] ) ) {
				return sprintf( '%s Subscription %s has %s: %s.', $error_prefix, $subscription_id, $key, isset( $data[ $key ] ) ? $data[ $key ] : '(missing)' );
			}
		}

		$morder = new MemberOrder( isset( $response['X-pmpro_orderid'] ) ? $response['X-pmpro_orderid'] : 0 );
		if ( empty( $morder->id ) ) {
			return $error_prefix . ' The order could not be found.';
		}

		// The subscription must not already be used by another order.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$other_order_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT o.id FROM $wpdb->pmpro_membership_orders o
				LEFT JOIN $wpdb->pmpro_membership_ordermeta om ON om.pmpro_membership_order_id = o.id AND om.meta_key = 'ccbill_subscription_id'
				WHERE o.id <> %d AND ( o.subscription_transaction_id = %s OR o.payment_transaction_id = %s OR om.meta_value = %s )
				LIMIT 1",
				$morder->id,
				$subscription_id,
				$subscription_id,
				$subscription_id
			)
		);
		if ( ! empty( $other_order_id ) ) {
			return sprintf( '%s Subscription %s is already used by order #%s.', $error_prefix, $subscription_id, $other_order_id );
		}

		// The subscription must have been created around the time of the order. CCBill's signupDate (YYYYMMDD) isn't in UTC,
		// so allow the day before the order's date (time zones) through 2 days after it (slow checkouts or delayed webhooks).
		$signup_date = ( isset( $data['signupDate'] ) && preg_match( '/^\d{8}$/', $data['signupDate'] ) ) ? strtotime( $data['signupDate'] ) : false;
		$order_date  = strtotime( gmdate( 'Y-m-d', $morder->getTimestamp( true ) ) );
		if ( empty( $signup_date ) || $signup_date < $order_date - DAY_IN_SECONDS || $signup_date > $order_date + 2 * DAY_IN_SECONDS ) {
			return sprintf( '%s Subscription %s signupDate (%s) is not close to the date of order #%s (%s).', $error_prefix, $subscription_id, isset( $data['signupDate'] ) ? $data['signupDate'] : '(missing)', $morder->id, gmdate( 'Ymd', $order_date ) );
		}
	} elseif ( in_array( $event_type, array( 'Cancellation', 'Expiration' ), true ) ) {
		// The subscription must no longer be active at CCBill. subscriptionStatus is 0 when it is inactive, 1 when it is active
		// but the customer has cancelled, and 2 when it is active and not cancelled (CCBill API Guide, viewSubscriptionStatus).
		if ( ! is_numeric( $data['subscriptionStatus'] ) || intval( $data['subscriptionStatus'] ) > 1 ) {
			return sprintf( '%s Subscription %s is not cancelled or expired at CCBill (subscriptionStatus: %s).', $error_prefix, $subscription_id, $data['subscriptionStatus'] );
		}
	} elseif ( 'RenewalSuccess' === $event_type ) {
		// CCBill must have rebilled the subscription more times than we have recorded renewals for it,
		// so that a subscription can't be replayed to add renewals that weren't paid. The first paid order is the initial sale.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$paid_orders = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $wpdb->pmpro_membership_orders
				WHERE subscription_transaction_id = %s AND status NOT IN ( 'error', 'token', 'pending', 'review' )",
				$subscription_id
			)
		);
		$recorded_renewals = max( 0, $paid_orders - 1 );
		if ( ! isset( $data['timesRebilled'] ) || intval( $data['timesRebilled'] ) <= $recorded_renewals ) {
			return sprintf( '%s Subscription %s has been rebilled %s times and %d renewals are already recorded.', $error_prefix, $subscription_id, isset( $data['timesRebilled'] ) ? $data['timesRebilled'] : '(missing)', $recorded_renewals );
		}
	}

	return '';
}

/**
 * Check that a NewSaleSuccess webhook's prices and currency match the order it is completing.
 *
 * The prices are compared to the ones that were sent to CCBill for this order at checkout. For orders
 * created before those were saved, they are calculated from the order and its checkout level instead.
 *
 * @since 1.3.1
 *
 * @param MemberOrder $morder   The order that the sale is for.
 * @param array       $response The sanitized webhook postback data.
 * @return string A description of what didn't match, or an empty string if everything matched.
 */
function pmpro_ccbill_check_sale_amounts( $morder, $response ) {
	$format = function ( $amount ) {
		return number_format( (float) $amount, 2, '.', '' );
	};

	$sent = get_pmpro_membership_order_meta( $morder->id, 'ccbill_checkout_prices', true );
	if ( is_array( $sent ) && isset( $sent['initialPrice'] ) && '' !== $sent['initialPrice'] ) {
		$expected_initial   = array( $format( $sent['initialPrice'] ) );
		$expected_recurring = ( isset( $sent['recurringPrice'] ) && '' !== $sent['recurringPrice'] ) ? $format( $sent['recurringPrice'] ) : '';
		$expected_currency  = isset( $sent['currencyCode'] ) ? $sent['currencyCode'] : '';
	} else {
		// Calculate the prices the same way as PMProGateway_CCBill::sendToCCBill(). The order total is also accepted for the initial price.
		$expected_initial = array(
			$format( pmpro_round_price( (float) $morder->subtotal + (float) $morder->getTaxForPrice( $morder->subtotal ) ) ),
			$format( pmpro_round_price( (float) $morder->total ) ),
		);

		// The level at checkout, including any discount code. Fall back to the order's level, like pmpro_ccbill_ChangeMembershipLevel().
		$level = get_pmpro_membership_order_meta( $morder->id, 'checkout_level', true );
		$level = is_array( $level ) ? (object) $level : null;
		if ( empty( $level ) || ! isset( $level->billing_amount ) ) {
			$level = empty( $morder->membership_id ) ? null : pmpro_getLevel( intval( $morder->membership_id ) );
		}
		if ( empty( $level ) ) {
			return 'The membership level for the order could not be found.';
		}

		$expected_recurring = '';
		if ( pmpro_isLevelRecurring( $level ) ) {
			$expected_recurring = $format( pmpro_round_price( (float) $level->billing_amount + (float) $morder->getTaxForPrice( $level->billing_amount ) ) );
		}
		$expected_currency = PMProGateway_CCBill::get_currency_code();
	}

	// The currency is the same for every level, but check it if CCBill sent it.
	if ( ! empty( $expected_currency ) && isset( $response['subscriptionCurrencyCode'] ) && '' !== $response['subscriptionCurrencyCode'] && intval( $response['subscriptionCurrencyCode'] ) !== intval( $expected_currency ) ) {
		return sprintf( 'The currency code was %s but %s was expected.', $response['subscriptionCurrencyCode'], $expected_currency );
	}

	if ( ! isset( $response['subscriptionInitialPrice'] ) || ! is_numeric( $response['subscriptionInitialPrice'] ) ) {
		return 'The initial price was missing.';
	}
	$paid_initial = $format( $response['subscriptionInitialPrice'] );
	if ( ! in_array( $paid_initial, $expected_initial, true ) ) {
		return sprintf( 'The initial price was %s but %s was expected.', $paid_initial, $expected_initial[0] );
	}

	// One-time payments have no recurring price to check (CCBill's sandbox sends one anyway).
	if ( '' === $expected_recurring ) {
		return '';
	}

	if ( ! isset( $response['subscriptionRecurringPrice'] ) || ! is_numeric( $response['subscriptionRecurringPrice'] ) ) {
		return 'The recurring price was missing.';
	}
	$paid_recurring = $format( $response['subscriptionRecurringPrice'] );
	if ( $paid_recurring !== $expected_recurring ) {
		return sprintf( 'The recurring price was %s but %s was expected.', $paid_recurring, $expected_recurring );
	}

	return '';
}

/**
 * Check whether an IP address is one of CCBill's webhook IP addresses.
 *
 * CCBill's webhook IP ranges are x.x.x.1-254 in these blocks: https://ccbill.com/doc/webhooks-user-guide
 *
 * @since 1.3.1
 *
 * @param string $ip The IP address.
 * @return bool True if the IP address is one of CCBill's.
 */
function pmpro_ccbill_is_ccbill_ip( $ip ) {
	if ( ! is_string( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
		return false;
	}

	$octets = explode( '.', $ip );
	$block  = $octets[0] . '.' . $octets[1] . '.' . $octets[2];

	return in_array( $block, array( '64.38.212', '64.38.215', '64.38.240', '64.38.241' ), true ) && $octets[3] >= 1 && $octets[3] <= 254;
}

/**
 * Get the IP address that a proxy or CDN forwarded a webhook request from.
 *
 * Cloudflare is supported by default: its CF-Connecting-IP header is used when the request came from one of
 * Cloudflare's IP addresses. Anyone can send that header straight to the site, so it is ignored otherwise.
 *
 * @since 1.3.1
 *
 * @param string $remote_ip The IP address that the request came from (REMOTE_ADDR).
 * @return string The forwarded IP address, or an empty string if the request wasn't forwarded by a known proxy.
 */
function pmpro_ccbill_get_webhook_forwarded_ip( $remote_ip ) {
	$forwarded_ip = '';
	if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && pmpro_ccbill_ip_in_ranges( $remote_ip, pmpro_ccbill_get_cloudflare_ip_ranges() ) ) {
		$forwarded_ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
	}

	/**
	 * Filter the IP address that a proxy or CDN forwarded a CCBill webhook request from.
	 *
	 * Use this for proxies or CDNs other than Cloudflare, such as Sucuri. Only return a forwarded IP address
	 * after checking that $remote_ip is one of your proxy's IP addresses: anyone can send a forwarding header
	 * straight to your site. Webhooks forwarded from a CCBill IP address are still confirmed through DataLink.
	 *
	 * @since 1.3.1
	 *
	 * @param string $forwarded_ip The forwarded IP address, or an empty string if the request wasn't forwarded by Cloudflare.
	 * @param string $remote_ip    The IP address that the request came from (REMOTE_ADDR).
	 */
	$forwarded_ip = apply_filters( 'pmpro_ccbill_webhook_forwarded_ip', $forwarded_ip, $remote_ip );

	return ( is_string( $forwarded_ip ) && filter_var( trim( $forwarded_ip ), FILTER_VALIDATE_IP ) ) ? trim( $forwarded_ip ) : '';
}

/**
 * Get Cloudflare's IP address ranges.
 *
 * From https://www.cloudflare.com/ips/ (checked 2026-12-21).
 *
 * @since 1.3.1
 *
 * @return array IPv4 and IPv6 ranges in CIDR notation.
 */
function pmpro_ccbill_get_cloudflare_ip_ranges() {
	return array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);
}

/**
 * Check whether an IP address is in any of the given ranges.
 *
 * @since 1.3.1
 *
 * @param string $ip     An IPv4 or IPv6 address.
 * @param array  $ranges Ranges in CIDR notation, e.g. 192.0.2.0/24 or 2001:db8::/32.
 * @return bool True if the IP address is in one of the ranges.
 */
function pmpro_ccbill_ip_in_ranges( $ip, $ranges ) {
	$ip_bin = ( is_string( $ip ) && filter_var( $ip, FILTER_VALIDATE_IP ) ) ? inet_pton( $ip ) : false;
	if ( false === $ip_bin ) {
		return false;
	}

	foreach ( $ranges as $range ) {
		$parts      = explode( '/', $range );
		$subnet_bin = inet_pton( $parts[0] );
		$bits       = isset( $parts[1] ) ? (int) $parts[1] : strlen( $ip_bin ) * 8;

		// Skip invalid ranges and ranges for the other IP version.
		if ( false === $subnet_bin || strlen( $subnet_bin ) !== strlen( $ip_bin ) ) {
			continue;
		}

		// Compare the whole bytes, then the remaining bits.
		$bytes     = intdiv( $bits, 8 );
		$remainder = $bits % 8;
		if ( substr( $ip_bin, 0, $bytes ) !== substr( $subnet_bin, 0, $bytes ) ) {
			continue;
		}
		if ( $remainder ) {
			$mask = ( 0xff << ( 8 - $remainder ) ) & 0xff;
			if ( ( ord( $ip_bin[ $bytes ] ) & $mask ) !== ( ord( $subnet_bin[ $bytes ] ) & $mask ) ) {
				continue;
			}
		}

		return true;
	}

	return false;
}

/**
 *  Change Membership Level for CCBill.
 * * @param  MemberOrder $morder
 * @param  array        $response The sanitized webhook postback data.
 * @return bool
 * @since 0.1
 */
function pmpro_ccbill_ChangeMembershipLevel( $morder, $response = array() ) {
	global $pmpro_level;

	pmpro_pull_checkout_data_from_order( $morder );

	// Never trust the level ID out of the request itself ($response['X-pmpro_levelid']) as the
	// source of the level to grant -- a webhook postback can be spoofed by anyone who can guess/
	// obtain an order ID, and it's only used below as a tamper/mismatch check for logging.
	// The order's `membership_id` column is set server-side at checkout, before the user is ever
	// sent to CCBill, and can't be influenced by the postback -- so it's the trustworthy fallback.
	if ( empty( $pmpro_level->id ) && ! empty( $morder->membership_id ) ) {
		$fallback_level = pmpro_getLevel( intval( $morder->membership_id ) );

		if ( ! empty( $fallback_level ) ) {
			pmpro_ccbill_webhook_log( sprintf( 'checkout_level order meta was missing for order #%s. Falling back to the order\'s stored membership_id (%s).', $morder->id, $morder->membership_id ) );
			$pmpro_level = $fallback_level;
		}
	}

	if ( empty( $pmpro_level->id ) ) {
		pmpro_ccbill_webhook_log( sprintf( 'No membership level could be determined for order #%s (user #%s). Aborting level change.', $morder->id, $morder->user_id ) );
		return false;
	}

	// Sanity/fraud check: the level ID CCBill echoed back should match what the order was
	// actually created for. A mismatch doesn't change what we grant (we always grant based on
	// the order's own trusted data above), but it's worth flagging for investigation.
	if ( ! empty( $response['X-pmpro_levelid'] ) && intval( $response['X-pmpro_levelid'] ) !== intval( $pmpro_level->id ) ) {
		pmpro_ccbill_webhook_log( sprintf( 'WARNING: X-pmpro_levelid (%s) in the postback does not match the level being granted (%s) for order #%s. Possible tampered/replayed request -- investigate.', $response['X-pmpro_levelid'], $pmpro_level->id, $morder->id ) );
	}

 	return pmpro_complete_async_checkout( $morder );
}

/**
 * Add Renewal Order
 *
 * On PMPro 3.6+ this hands off to the core recurring payment helpers, which look the
 * subscription up directly by subscription_transaction_id. That means renewals are
 * processed even when no prior PMPro order exists for the subscription (e.g. it was
 * linked manually via Memberships > Subscriptions > Link Subscription), the order is
 * tagged with the subscription's level rather than the user's current level, and
 * failure emails are rate limited.
 *
 * Older PMPro versions fall back to the legacy handler.
 *
 * @see https://github.com/strangerstudios/pmpro-ccbill/issues/62
 *
 * @param  array  $response The sanitized webhook postback data.
 * @param  string $status   'success' or 'error'.
 * @return void
 */
function pmpro_ccbill_AddRenewal( array $response, $status = 'success' ) : void {
	// PMPro < 3.6 doesn't have the helpers. Use the legacy handler, which exits on its own.
	if ( ! function_exists( 'pmpro_handle_recurring_payment_succeeded_at_gateway' ) || ! function_exists( 'pmpro_handle_recurring_payment_failure_at_gateway' ) ) {
		pmpro_ccbill_AddRenewal_legacy( $response, $status );
		return;
	}

	$order_data = pmpro_ccbill_get_order_data_from_response( $response, $status );

	if ( 'error' === $status ) {
		pmpro_ccbill_webhook_log( pmpro_handle_recurring_payment_failure_at_gateway( $order_data ) );
	} else {
		pmpro_ccbill_webhook_log( pmpro_handle_recurring_payment_succeeded_at_gateway( $order_data ) );
	}
}

/**
 * Build the order data array for the core recurring payment helpers from a CCBill
 * RenewalSuccess / RenewalFailure postback.
 *
 * Keys must match MemberOrder property names; the helpers copy anything that
 * property_exists() on the order. user_id, membership_id, status, gateway and
 * gateway_environment are set by the helpers from the subscription record.
 *
 * @param  array  $response The sanitized webhook postback data.
 * @param  string $status   'success' or 'error'.
 * @return array
 */
function pmpro_ccbill_get_order_data_from_response( array $response, $status = 'success' ) : array {
	$subscription_id = $response['subscriptionId'] ?? '';
	$timestamp       = $response['timestamp'] ?? '';

	$order_data = array(
		'gateway'                     => 'ccbill',
		'gateway_environment'         => get_option( 'pmpro_gateway_environment' ),
		'subscription_transaction_id' => $subscription_id,
		'payment_transaction_id'      => $response['transactionId'] ?? '',
		'timestamp'                   => is_numeric( $timestamp ) ? (int) $timestamp : strtotime( $timestamp ), // Convert to a timestamp if it's not already passed through.
		'payment_type'                => ! empty( $response['paymentType'] ) ? $response['paymentType'] : 'CCBill',
		'cardtype'                    => $response['cardType'] ?? '',
	);

	// CCBill doesn't send a billing address with renewals. Reuse the address from the
	// most recent order on this subscription, as the legacy handler did.
	$billing_lookup = new MemberOrder();
	$billing_lookup->subscription_transaction_id = $subscription_id;
	$billing_lookup->find_billing_address();
	if ( ! empty( $billing_lookup->billing ) && ! empty( $billing_lookup->billing->street ) ) {
		$order_data['billing'] = $billing_lookup->billing;
	}

	if ( 'error' === $status ) {
		$order_data['notes'] = sprintf(
			__( 'Renewal failed: %1$s (%2$s). Retry on %3$s.', 'pmpro-ccbill' ),
			$response['failureReason'] ?? '',
			$response['failureCode'] ?? '',
			$response['nextRetryDate'] ?? ''
		);
	} else {
		$total    = $response['accountingAmount'] ?? 0;
		$card_exp = $response['expDate'] ?? ''; // MMYY

		$order_data['accountnumber']   = ! empty( $response['last4'] ) ? hideCardNumber( $response['last4'], false ) : ''; // No dashes, to match the format of existing CCBill orders.
		$order_data['expirationmonth'] = substr( $card_exp, 0, 2 );
		$order_data['expirationyear']  = strlen( $card_exp ) >= 4 ? '20' . substr( $card_exp, 2 ) : '';
		$order_data['subtotal']        = $total;
		$order_data['total']           = $total;
	}

	return $order_data;
}

/**
 * Legacy renewal handler for PMPro < 3.6.
 *
 * Requires a prior order for the subscription and bails if none exists. Remove once
 * PMPro 3.6 is this Add On's minimum supported version.
 *
 * @param  array  $response
 * @param  string $status
 * @return void
 */
function pmpro_ccbill_AddRenewal_legacy( array $response, $status = 'success' ) : void {
	$transaction_id  = $response['transactionId'];
	$subscription_id = $response['subscriptionId'];
	$timestamp       = is_numeric( $response['timestamp'] ) ? $response['timestamp'] : strtotime( $response['timestamp'] ); // Convert to a timestamp if it's not already passed through.
	$payment_type    = $response['paymentType'];
	$card_type       = $response['cardType'];
	$renewal_date    = $response['renewalDate'];
	
	$morder          = new MemberOrder();
	$morder->getMemberOrderByPaymentTransactionID( $transaction_id );

	if ( empty( $morder->id ) ) {
		/**
		 * Order doesn't exist
		 */
		$old_order    = new MemberOrder();
		$old_order->getLastMemberOrderBySubscriptionTransactionID( $subscription_id );

		pmpro_ccbill_webhook_log( 'old_order ID: ' . $old_order->id );

		// Original subscription order cannot be found. Let's Bail.
		if ( empty( $old_order ) || empty( $old_order->id ) ) {
			pmpro_ccbill_webhook_log( sprintf( __( "Couldn't find the original subscription: (%s).", 'pmpro_ccbill' ), $subscription_id ) );
			pmpro_ccbill_Exit();
		}

		$user_id = $old_order->user_id;
		$user    = get_userdata( $user_id );

		// No user found for this order anymore.
		if ( empty( $user ) ) {
			pmpro_ccbill_webhook_log( sprintf( __( "Couldn't find the old order's user. Order ID (%s).", 'pmpro_ccbill' ), $old_order->id ) );
			pmpro_ccbill_Exit();
		}

		$user->membership_level = pmpro_getMembershipLevelForUser( $user_id );

		// Log the user ID only for security reasons.
		pmpro_ccbill_webhook_log( 'WP User ID: ' . $user_id );

		// Create a new order now.
		$order = new MemberOrder();
		$order->user_id                     = $user_id;
		$order->status                      = $status;
		$order->membership_id               = $user->membership_level->id;
		$order->payment_transaction_id      = $transaction_id;
		$order->subscription_transaction_id = $subscription_id;
		$order->gateway                     = get_option( 'pmpro_gateway' );
		$order->gateway_environment         = get_option( 'pmpro_gateway_environment' );
		$order->timestamp                   = $timestamp;
		$order->payment_type                = $payment_type;
		$order->cardtype                    = $card_type;

		$order->find_billing_address();

		if ( 'error' === $status ) {

			do_action( 'pmpro_subscription_payment_failed', $old_order );

			$order->notes = sprintf( __( 'Renewal failed: %s (%s). Retry on %s.', 'pmpro_ccbill' ) , $response['failureReason'], $response['failureCode'], $response['nextRetryDate'] );
			$order->saveOrder();

			// Email the customer about this failure.
			$pmproemail = new PMProEmail();
			$pmproemail->sendBillingFailureEmail( $user, $order );

			// Email admin so they are aware of the failure
			$pmproemail = new PMProEmail();
			$pmproemail->sendBillingFailureAdminEmail(get_bloginfo("admin_email"), $order);

			// Write to the log
			pmpro_ccbill_webhook_log( sprintf( __( 'Renewal failed (%s) for subscription # (%s).', 'pmpro_ccbill' ), $response['failureReason'], $subscription_id ) );
			pmpro_ccbill_Exit();

		} else {
			$card_number    = $response['last4'];
			$card_exp       = $response['expDate'];
			$total          = $response['accountingAmount'];
			$card_exp_month = substr( $card_exp, 0, 2 );
			$card_exp_year  = '20' . substr( $card_exp, 2 );

			$order->accountnumber   = 'XXXXXXXXXXXX' . $card_number;
			$order->expirationmonth = $card_exp_month;
			$order->expirationyear  = $card_exp_year;
			$order->subtotal        = $total;
			$order->total           = $total;

			// CCBill rebills include tax, but the webhook only sends the total. If the total is the subscription's
			// billing amount plus tax, record the tax separately. Otherwise, such as for subscriptions that were
			// created without tax, the whole amount stays as the subtotal.
			$subscription = $old_order->get_subscription();
			if ( ! empty( $subscription ) ) {
				$billing_amount = pmpro_round_price( $subscription->get_billing_amount() );
				$tax            = pmpro_round_price( $old_order->getTaxForPrice( $billing_amount ) );
				if ( $tax > 0 && pmpro_round_price_as_string( $billing_amount + $tax ) === pmpro_round_price_as_string( $total ) ) {
					$order->subtotal = $billing_amount;
					$order->tax      = $tax;
				}
			}
		}

		// Save the order before sending the email.
		$order->saveOrder();

		if ( $order->id ) {
			$order->getMemberOrderByID( $order->id );

			/**
			 * Send customer email
			 */
			$email = new PMProEmail();
			$email->sendInvoiceEmail( $user, $order );

			pmpro_ccbill_webhook_log( sprintf( __( 'Order created (%1$s) for subscription # (%2$s).', 'pmpro_ccbill' ), $order->id, $subscription_id ) );

			do_action( 'pmpro_subscription_payment_completed', $order, $response );
		}

	} else {
		/**
		 * Order exists, log and exit
		 */
		pmpro_ccbill_webhook_log( sprintf( __( 'An order with that payment ID (%s) already exists.', 'pmpro_ccbill' ), $transaction_id ) );
	}
	
	pmpro_ccbill_Exit();

}

/**
 * Cancel level for a subscription. Deprecated, call pmpro_handle_subscription_cancellation_at_gateway instead.
 *
 * @param MemberOrder $morder The order object.
 * return bool True if the cancellation was successful, false otherwise.
 * @since 1.3.1
 * @deprecated 1.3.1
 */
function pmpro_ccbill_RecurringCancel( $morder ) {
	_deprecated_function( __FUNCTION__, '1.3.1', 'pmpro_handle_subscription_cancellation_at_gateway' );

	global $pmpro_error;
	$worked = pmpro_cancelMembershipLevel( $morder->membership_level->id, $morder->user_id, 'inactive' );

	if ( $worked === true ) {
		//send an email to the member
		$myemail = new PMProEmail();
		$myemail->sendCancelEmail();
		//send an email to the admin
		$myemail = new PMProEmail();
		$myemail->sendCancelAdminEmail( $morder->user, $morder->membership_level->id );
		
		pmpro_ccbill_webhook_log( sprintf( __( "Subscription Cancelled (%s)", 'pmpro-ccbill'), $morder->csubscription_transaction_id ) );

		return true;
	} else {
		return false;
	}
}

/*
	Add message to webhook string
*/
function pmpro_ccbill_webhook_log( $s ) {
	global $logstr;
	$logstr .= "\t" . $s . "\n";
}
/**
 * Mask the customer's personal data in webhook data before it is logged. The email and last name are only partially masked.
 *
 * Event types, IDs, amounts and the X-pmpro_* fields are kept so that webhooks can still be debugged.
 *
 * @since 1.2
 *
 * @param array $data The webhook request data.
 * @return array The webhook data with personal data masked.
 */
function pmpro_ccbill_redact_webhook_data( $data ) {
	/**
	 * Filter the webhook fields that are masked in the CCBill webhook log.
	 *
	 * @since 1.2
	 *
	 * @param array $keys The webhook field names to mask.
	 */
	$redacted_keys = apply_filters( 'pmpro_ccbill_webhook_log_redacted_keys', array(
		'firstName',
		'lastName',
		'email',
		'address1',
		'address2',
		'city',
		'state',
		'postalCode',
		'phoneNumber',
		'ipAddress',
		'username',
		'bin',
		'last4',
		'expDate',
	) );
	$redacted_keys = array_map( 'strtolower', $redacted_keys );

	foreach ( $data as $key => $value ) {
		// Never log passwords.
		if ( 'password' === strtolower( $key ) ) {
			unset( $data[ $key ] );
			continue;
		}

		if ( ! in_array( strtolower( $key ), $redacted_keys, true ) || '' === $value ) {
			continue;
		}

		// Keep part of the email and last name so that log entries can be matched to a customer.
		$at = is_string( $value ) ? strpos( $value, '@' ) : false;
		if ( ! is_string( $value ) ) {
			$data[ $key ] = '[redacted]';
		} elseif ( 'email' === strtolower( $key ) && false !== $at ) {
			$visible      = min( 2, (int) floor( $at / 2 ) );
			$data[ $key ] = substr( $value, 0, $visible ) . '***' . substr( $value, $at );
		} elseif ( 'lastname' === strtolower( $key ) ) {
			$data[ $key ] = mb_substr( $value, 0, 1 ) . '***';
		} else {
			$data[ $key ] = '[redacted]';
		}
	}

	return $data;
}

/*
	Output webhook log and exit;
*/
function pmpro_ccbill_Exit( $redirect = false ) {
	global $logstr;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: the raw request is only written to the debug log.
	$logstr = var_export( pmpro_ccbill_redact_webhook_data( $_REQUEST ), true ) . sprintf( __( 'Logged On: %s', 'pmpro-ccbill' ), date_i18n("m/d/Y H:i:s") ) . "\n" . $logstr . "\n-------------\n";
	//log in file or email?
	if ( defined( 'PMPRO_CCBILL_DEBUG' ) && PMPRO_CCBILL_DEBUG === 'log' ) {
		//file, in PMPro's restricted uploads directory so it can't be fetched directly.
		if ( function_exists( 'pmpro_get_restricted_file_path' ) ) {
			$logfile = apply_filters( 'pmpro_ccbill_webhook_logfile', pmpro_get_restricted_file_path( 'logs', 'ccbill-webhook.txt' ) );
			$loghandle = fopen( $logfile, "a+" );
			fwrite( $loghandle, $logstr );
			fclose( $loghandle );
		}
	} elseif ( defined( 'PMPRO_CCBILL_DEBUG' ) && false !== PMPRO_CCBILL_DEBUG ) {
		//email
		if ( strpos( PMPRO_CCBILL_DEBUG, "@" ) ) {
			$log_email = PMPRO_CCBILL_DEBUG;	//constant defines a specific email address
		} else {
			$log_email = get_option("admin_email");
		}

		wp_mail($log_email, get_option("blogname") . ' ' . __( "CCBill Webhook Log", 'pmpro-ccbill' ), nl2br($logstr));
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: only used to build the confirmation page redirect.
	if ( !empty( $_REQUEST['pmpro_orderid'] ) ){
		//Coming back from the gateway, lets redirect back to membership confirmation
		$morder = new MemberOrder( intval( $_REQUEST['pmpro_orderid'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: only used to build the confirmation page redirect.
		
		if ( !empty( $morder ) ) {
			$redirect = pmpro_url( "confirmation", "?level=" . $morder->membership_id );
		}
	}

	if ( ! empty( $redirect ) ) {
		wp_redirect( $redirect ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- pmpro_url() is filterable and may legitimately point to another host (e.g. Network Subsite).
	}

	exit;
}
