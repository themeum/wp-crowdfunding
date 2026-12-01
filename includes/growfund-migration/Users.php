<?php
/**
 * Gives existing users the Growfund roles and profile data they need.
 *
 * Only additive: roles are added (never removed), Growfund user meta is only
 * written when empty, and the user's WordPress name, email and password are
 * never touched. No users are created.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

use Growfund\Constants\Status\FundraiserStatus;
use Growfund\Constants\UserTypes\Backer;
use Growfund\Constants\UserTypes\Donor;
use Growfund\Constants\UserTypes\Fundraiser;
use Growfund\DTO\AddressDTO;
use Growfund\DTO\Backer\UpdateBackerDTO;
use Growfund\DTO\Donor\UpdateDonorDTO;
use Growfund\DTO\Pledge\PledgeBackerDTO;
use Growfund\Supports\User as GrowfundUser;
use Growfund\Supports\UserMeta;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Users' ) ) {

	class Users {

		/**
		 * @param int $user_id User ID.
		 * @return void
		 */
		public static function make_fundraiser( $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user || GrowfundUser::is_admin( $user ) ) {
				return;
			}
			if ( ! GrowfundUser::is_fundraiser( $user ) ) {
				$user->add_role( Fundraiser::ROLE );
			}
			self::add_meta_if_empty( $user_id, 'status', FundraiserStatus::ACTIVE );
		}

		/**
		 * Backer (pledge mode) or donor (donation mode), plus profile details
		 * from a contribution's user_info snapshot.
		 *
		 * @param int             $user_id  User ID.
		 * @param bool            $donation Donation mode.
		 * @param PledgeBackerDTO $info     Contributor details.
		 * @return bool Whether the user is a Growfund backer/donor now. Admins
		 *              and fundraisers keep their role and are not.
		 */
		public static function make_contributor( $user_id, $donation, PledgeBackerDTO $info ) {
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				return false;
			}

			$role       = $donation ? Donor::ROLE : Backer::ROLE;
			$has_role   = GrowfundUser::has_role( $user, $role );
			$can_assign = ! GrowfundUser::is_admin( $user ) && ! GrowfundUser::is_fundraiser( $user );

			// Same rule as Growfund's own migration (PledgeMigrationService::ensure_user_role()).
			if ( $can_assign && ! $has_role ) {
				$user->add_role( $role );
				$has_role = true;
			}

			// Prepared as the DTO Growfund's profile update uses; its meta fields
			// are selected the same way UserService::update() selects them.
			$data = $info->to_array();
			$dto  = $donation ? UpdateDonorDTO::from_array( $data ) : UpdateBackerDTO::from_array( $data );

			foreach ( $dto->get_meta( array( 'username' ) ) as $key => $value ) {
				if ( null !== $value ) {
					self::add_meta_if_empty( $user_id, $key, $value );
				}
			}

			return $has_role;
		}

		/**
		 * The user_info snapshot Growfund stores with a contribution.
		 *
		 * @param \WC_Order $order Order.
		 * @return PledgeBackerDTO
		 */
		public static function info_from_order( \WC_Order $order ) {
			$billing  = self::address(
				AddressDTO::from_array(
					array(
						'address'   => $order->get_billing_address_1(),
						'address_2' => $order->get_billing_address_2(),
						'city'      => $order->get_billing_city(),
						'state'     => $order->get_billing_state(),
						'zip_code'  => $order->get_billing_postcode(),
						'country'   => $order->get_billing_country(),
					)
				)
			);
			$shipping = self::address(
				AddressDTO::from_array(
					array(
						'address'   => $order->get_shipping_address_1(),
						'address_2' => $order->get_shipping_address_2(),
						'city'      => $order->get_shipping_city(),
						'state'     => $order->get_shipping_state(),
						'zip_code'  => $order->get_shipping_postcode(),
						'country'   => $order->get_shipping_country(),
					)
				)
			);

			return PledgeBackerDTO::from_array(
				array(
					'id'                      => $order->get_customer_id() ? (string) $order->get_customer_id() : '',
					'first_name'              => $order->get_billing_first_name(),
					'last_name'               => $order->get_billing_last_name(),
					'email'                   => $order->get_billing_email(),
					'phone'                   => $order->get_billing_phone(),
					'image'                   => null,
					'shipping_address'        => $shipping,
					'billing_address'         => $billing,
					'is_billing_address_same' => $billing === $shipping,
				)
			);
		}

		/**
		 * An address as Growfund stores it. AddressDTO declares a public $casts,
		 * so the address fields are picked explicitly.
		 *
		 * @param AddressDTO $address Address.
		 * @return array
		 */
		protected static function address( AddressDTO $address ) {
			return $address->only( array( 'address', 'address_2', 'city', 'state', 'zip_code', 'country' ) );
		}

		protected static function add_meta_if_empty( $user_id, $key, $value ) {
			$current = UserMeta::get( (int) $user_id, $key );
			if ( '' === $current || null === $current || false === $current || array() === $current ) {
				UserMeta::update( (int) $user_id, $key, $value );
			}
		}
	}
}
