<?php
/**
 * Crowdfunding products → Growfund campaigns, with their categories, tags,
 * rewards, reward items and campaign updates; campaign authors become
 * Growfund fundraisers.
 *
 * Per batch of products, independent of its size: 2 source reads (posts,
 * meta) + term reads, then one bulk INSERT per destination post type, one
 * bulk meta INSERT, one term relationship INSERT, the ID map rows and the
 * fundraiser role/meta writes. The products are only read.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Steps;

use Growfund\Constants\Campaign\AppreciationType;
use Growfund\Constants\Campaign\GoalType;
use Growfund\Constants\Campaign\ReachingAction;
use Growfund\Constants\Campaign\SuggestedOptionType;
use Growfund\Constants\Reward\QuantityType;
use Growfund\Constants\Reward\RewardType;
use Growfund\Constants\Reward\TimeLimitType;
use Growfund\Constants\RewardItem\RewardItemType;
use Growfund\Constants\Status\CampaignStatus;
use Growfund\Constants\Status\FundraiserStatus;
use Growfund\DTO\Campaign\UpdateCampaignDTO;
use Growfund\DTO\CampaignPost\CampaignPostDTO;
use Growfund\DTO\Pledge\PledgeRewardDTO;
use Growfund\DTO\RewardDTO;
use Growfund\DTO\RewardItemWithQuantityDTO;
use Growfund\PostTypes\Campaign;
use Growfund\PostTypes\CampaignPost;
use Growfund\PostTypes\Reward;
use Growfund\PostTypes\RewardItem;
use Growfund\Supports\Location;
use Growfund\Taxonomies\Category;
use Growfund\Taxonomies\Tag;
use WPCF\Growfund_Migration\Core\Abstract_Step;
use WPCF\Growfund_Migration\Core\Batch_Result;
use WPCF\Growfund_Migration\Core\Context;
use WPCF\Growfund_Migration\Core\Db;
use WPCF\Growfund_Migration\Core\Id_Map;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Writers\Meta_Writer;
use WPCF\Growfund_Migration\Writers\Post_Writer;
use WPCF\Growfund_Migration\Writers\Term_Writer;
use WPCF\Growfund_Migration\Writers\User_Writer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Campaign_Step' ) ) {

	class Campaign_Step extends Abstract_Step {

		const SOURCE_KEY = '_wpcf_source_id';

		public function key() {
			return 'campaigns';
		}

		public function label() {
			return __( 'Campaigns', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 50;
		}

		public function count_total() {
			return Source::count_campaigns();
		}

		public function next_ids( $cursor, $limit ) {
			return Source::campaign_ids( $cursor, $limit );
		}

		public function tables() {
			return array( 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'usermeta' );
		}

		public function map_entity() {
			return Id_Map::CAMPAIGN;
		}

		public function process( array $ids ) {
			$result = new Batch_Result();
			// Already in Growfund (a sync run, or a retry after a lost response).
			$done = Id_Map::targets( Id_Map::CAMPAIGN, $ids );
			if ( $done ) {
				$result->skipped( count( $done ) );
				$ids = array_values( array_diff( $ids, array_keys( $done ) ) );
				if ( ! $ids ) {
					return $result;
				}
			}
			$products = Source::posts( $ids );
			$meta     = Source::post_meta( $ids, Source::CAMPAIGN_META );
			$donation = $this->ctx->is_donation_mode();

			/* 1. Transform. */
			$campaigns = array();
			foreach ( $ids as $id ) {
				$product = isset( $products[ $id ] ) ? $products[ $id ] : null;
				if ( ! $product || 'product' !== $product->post_type ) {
					$result->skipped();
					continue;
				}
				$m      = isset( $meta[ $id ] ) ? $meta[ $id ] : array();
				$status = $this->status( $product, $m );
				$campaigns[ $id ] = array(
					'product' => $product,
					'meta'    => $m,
					'dto'     => $this->campaign_dto( $product, $m, $status ),
				);
			}
			if ( ! $campaigns ) {
				return $result;
			}

			/* 2. Campaign posts. */
			$wanted = array();
			foreach ( $campaigns as $id => $c ) {
				$wanted[ $id ] = array( (string) $c['product']->post_name, 0 );
			}
			$slugs = Post_Writer::unique_slugs( Campaign::NAME, $wanted, true );

			$posts = array();
			foreach ( $campaigns as $id => $c ) {
				$product      = $c['product'];
				$dto          = $c['dto'];
				$posts[ $id ] = array(
					'post_type'      => Campaign::NAME,
					'post_title'     => $dto->title,
					'post_name'      => $slugs[ $id ],
					'post_content'   => $dto->description,
					'post_status'    => $this->post_status( $product, $dto->status ),
					'post_author'    => (int) $product->post_author,
					'post_date'      => $product->post_date,
					'post_date_gmt'  => $product->post_date_gmt,
					'comment_status' => 'open',
					'ping_status'    => 'closed',
				);
			}
			$campaign_ids = Post_Writer::insert( $this->ctx, $posts );

			$post_meta = array();
			$map       = array();
			foreach ( $campaigns as $id => $c ) {
				$campaign_id = $campaign_ids[ $id ];
				$dto         = $c['dto'];
				$dto->id     = $campaign_id;
				$post_meta[] = array( $campaign_id, self::SOURCE_KEY, $id );
				foreach ( $this->filled_meta( $dto ) as $key => $value ) {
					$post_meta[] = array( $campaign_id, Growfund::key( $key ), $value );
				}
				// Not part of UpdateCampaignDTO; Growfund keeps it as its own flag.
				if ( CampaignStatus::COMPLETED === $dto->status ) {
					$post_meta[] = array( $campaign_id, Growfund::key( 'is_ended' ), true );
				}
				$map[] = array( $id, 0, $campaign_id );
			}

			/* 3. Rewards (pledge mode) and campaign updates. */
			$reward_map = $donation ? array() : $this->rewards( $campaigns, $campaign_ids, $post_meta );
			$this->updates( $campaigns, $campaign_ids, $post_meta );

			Meta_Writer::insert( 'postmeta', $post_meta );
			Id_Map::add( Id_Map::CAMPAIGN, $map );
			Id_Map::add( Id_Map::REWARD, $reward_map );

			/* 4. Categories and tags. */
			$this->terms( array_keys( $campaigns ), $campaign_ids );

			/* 5. Authors become fundraisers. */
			$authors = array();
			foreach ( $campaigns as $c ) {
				if ( (int) $c['product']->post_author ) {
					$authors[] = (int) $c['product']->post_author;
				}
			}
			self::make_fundraisers( $this->ctx, $authors );

			$result->migrated( count( $campaigns ) );
			return $result;
		}

		/**
		 * Give users the fundraiser role (admins keep theirs) and an active
		 * fundraiser status where they have none.
		 *
		 * @param Context $ctx      Context.
		 * @param int[]   $user_ids User IDs.
		 * @return void
		 */
		public static function make_fundraisers( Context $ctx, array $user_ids ) {
			$existing = User_Writer::existing( $user_ids );
			if ( ! $existing ) {
				return;
			}
			$caps    = User_Writer::caps( $ctx, array_keys( $existing ) );
			$outcome = User_Writer::add_role( $ctx, $caps, Growfund::ROLE_FUNDRAISER, array( \Growfund\Constants\UserTypes\Admin::ROLE ) );
			$meta    = array();
			foreach ( $outcome as $user_id => $what ) {
				if ( User_Writer::OUTCOME_BLOCKED !== $what ) {
					$meta[ $user_id ] = array( 'status' => FundraiserStatus::ACTIVE );
				}
			}
			User_Writer::fill_meta( $meta );
		}

		/**
		 * Whether the product is scheduled: WordPress' "future" status, or a
		 * publish date that has not come yet.
		 */
		protected function is_future( $product ) {
			if ( 'future' === $product->post_status ) {
				return true;
			}
			$date = (string) $product->post_date_gmt;
			return 'publish' === $product->post_status && '' !== $date && '0000-00-00 00:00:00' !== $date && strtotime( $date . ' UTC' ) > time();
		}

		/**
		 * The campaign's post_status: trash for trashed products, draft for
		 * future-dated ones (never "future", which would need a publish cron),
		 * Growfund's default otherwise.
		 */
		protected function post_status( $product, $status ) {
			if ( CampaignStatus::TRASHED === $status ) {
				return 'trash';
			}
			if ( $this->is_future( $product ) ) {
				return 'draft';
			}
			return Campaign::DEFAULT_POST_STATUS;
		}

		/**
		 * Growfund campaign status (kept in meta).
		 */
		protected function status( $product, array $meta ) {
			if ( $this->is_future( $product ) ) {
				return CampaignStatus::DRAFT;
			}
			switch ( $product->post_status ) {
				case 'publish':
					$status = CampaignStatus::PUBLISHED;
					break;
				case 'pending':
					$status = CampaignStatus::PENDING;
					break;
				case 'trash':
					return CampaignStatus::TRASHED;
				default:
					return CampaignStatus::DRAFT;
			}
			$end = self::end_date( $meta );
			if ( CampaignStatus::PUBLISHED === $status && null !== $end && strtotime( $end ) < time() ) {
				return CampaignStatus::COMPLETED;
			}
			return $status;
		}

		/**
		 * The campaign, prepared as Growfund's UpdateCampaignDTO (the same shape
		 * CampaignService::update() stores).
		 *
		 * @return UpdateCampaignDTO
		 */
		protected function campaign_dto( $product, array $meta, $status ) {
			$get = function ( $key ) use ( $meta ) {
				return isset( $meta[ $key ] ) ? (string) $meta[ $key ] : '';
			};

			$images = array_filter( array_map( 'absint', explode( ',', $get( '_product_image_gallery' ) ) ) );
			$thumb  = (int) $get( '_thumbnail_id' );
			if ( $thumb ) {
				array_unshift( $images, $thumb );
			}
			$images = array_values( array_unique( $images ) );

			$video = $get( 'wpneo_funding_video' );
			$start = $get( '_nf_duration_start' );
			$start = ( '' !== $start && strtotime( $start ) ) ? $start : $product->post_date_gmt;
			$end   = self::end_date( $meta );
			$min   = Growfund::cents( $get( 'wpneo_funding_minimum_price' ) );
			$max   = Growfund::cents( $get( 'wpneo_funding_maximum_price' ) );
			$goal  = Growfund::cents( $get( '_nf_funding_goal' ) );

			$data = array(
				'title'                  => $product->post_title,
				'slug'                   => $product->post_name,
				// Growfund shows the description as plain text, so any markup would appear on the page.
				'description'            => trim( wp_strip_all_tags( strip_shortcodes( '' !== trim( (string) $product->post_excerpt ) ? $product->post_excerpt : $product->post_content ) ) ),
				'fundraiser_id'          => (int) $product->post_author,
				'story'                  => wpautop( $product->post_content ),
				'images'                 => $images,
				'video'                  => '' !== $video ? array(
					'id'  => wp_generate_uuid4(),
					'url' => $video,
				) : null,
				'is_featured'            => false,
				'start_date'             => Growfund::sql_date( $start ),
				'end_date'               => null !== $end ? Growfund::sql_date( $end ) : null,
				'location'               => $get( '_nf_location' ),
				'show_collaborator_list' => filter_var( $get( 'wpneo_show_contributor_table' ), FILTER_VALIDATE_BOOLEAN ),
				'status'                 => $status,
				'has_goal'               => $goal > 0,
				'goal_type'              => GoalType::RAISED_AMOUNT,
				'goal_amount'            => $goal,
				// "Never end" keeps taking contributions after the goal; every other
				// WP Crowdfunding end method stops once the goal is reached.
				'reaching_action'        => 'never_end' === $get( 'wpneo_campaign_end_method' ) ? ReachingAction::CONTINUE : ReachingAction::CLOSE,
			);

			if ( $this->ctx->is_donation_mode() ) {
				$options = array_values( array_filter( array_map( 'trim', explode( ',', $get( 'wpcf_predefined_pledge_amount' ) ) ), 'strlen' ) );
				$suggest = array();
				foreach ( $options as $index => $amount ) {
					$suggest[] = array(
						'amount'     => Growfund::cents( $amount ),
						'is_default' => 0 === $index,
					);
				}
				$data['suggested_options']     = $suggest;
				// WP Crowdfunding always accepted a typed amount.
				$data['allow_custom_donation'] = true;
				$data['suggested_option_type'] = SuggestedOptionType::AMOUNT_ONLY;
				$data['min_donation_amount']   = $min;
				$data['max_donation_amount']   = $max;
				$data['has_tribute']           = false;
			} else {
				$data['appreciation_type']           = AppreciationType::GOODIES;
				$data['allow_pledge_without_reward'] = true;
				$data['min_pledge_amount']           = $min;
				$data['max_pledge_amount']           = $max;
			}

			return UpdateCampaignDTO::from_array( $data );
		}

		/**
		 * The DTO's meta fields, leaving out those WP Crowdfunding has no value
		 * for so Growfund's defaults still apply.
		 */
		protected function filled_meta( UpdateCampaignDTO $dto ) {
			return array_filter(
				$dto->get_meta( array( 'collaborators' ) ),
				function ( $value ) {
					return null !== $value;
				}
			);
		}

		/**
		 * Each WP Crowdfunding reward → a Growfund reward item plus a reward.
		 *
		 * @param array $campaigns    Product ID => prepared campaign.
		 * @param array $campaign_ids Product ID => campaign ID.
		 * @param array $post_meta    Meta rows (appended to).
		 * @return array ID map rows for the rewards.
		 */
		protected function rewards( array $campaigns, array $campaign_ids, array &$post_meta ) {
			$entries = array();
			foreach ( $campaigns as $product_id => $c ) {
				$raw = isset( $c['meta']['wpneo_reward'] ) ? $c['meta']['wpneo_reward'] : '';
				foreach ( Source::rewards( $raw ) as $index => $reward ) {
					$entries[ $product_id . ':' . $index ] = array(
						'product_id'  => $product_id,
						'index'       => $index,
						'campaign_id' => $campaign_ids[ $product_id ],
						'author'      => (int) $c['product']->post_author,
						'reward'      => $reward,
					);
				}
			}
			if ( ! $entries ) {
				return array();
			}

			// Reward items: one post type for the whole site, so their slugs are
			// unique site-wide (like wp_unique_post_slug() for a flat post type).
			$wanted = array();
			foreach ( $entries as $key => $e ) {
				$wanted[ $key ] = array( Post_Writer::slug( sprintf( 'Reward %d', $e['index'] + 1 ) ), 0 );
			}
			$item_slugs = Post_Writer::unique_slugs( RewardItem::NAME, $wanted, false );

			$items = array();
			foreach ( $entries as $key => $e ) {
				$items[ $key ] = array(
					'post_type'   => RewardItem::NAME,
					'post_title'  => sprintf( 'Reward %d', $e['index'] + 1 ),
					'post_name'   => $item_slugs[ $key ],
					'post_status' => RewardItem::DEFAULT_POST_STATUS,
					'post_author' => $e['author'],
					'post_parent' => $e['campaign_id'],
				);
			}
			$item_ids = Post_Writer::insert( $this->ctx, $items );

			$rewards = array();
			$dtos    = array();
			foreach ( $entries as $key => $e ) {
				$reward      = $e['reward'];
				$image       = isset( $reward['wpneo_rewards_image_field'] ) ? absint( $reward['wpneo_rewards_image_field'] ) : 0;
				$description = isset( $reward['wpneo_rewards_description'] ) ? (string) $reward['wpneo_rewards_description'] : '';
				$title       = sprintf( 'Reward %d', $e['index'] + 1 );
				$limit       = isset( $reward['wpneo_rewards_item_limit'] ) ? absint( $reward['wpneo_rewards_item_limit'] ) : 0;

				if ( $image ) {
					$post_meta[] = array( $item_ids[ $key ], '_thumbnail_id', $image );
				}
				$post_meta[] = array( $item_ids[ $key ], Growfund::key( 'type' ), RewardItemType::PHYSICAL );

				$dtos[ $key ] = RewardDTO::from_array(
					array(
						'campaign_id'             => $e['campaign_id'],
						'title'                   => $title,
						'description'             => $description,
						'image'                   => $image ? $image : null,
						'amount'                  => Growfund::cents( isset( $reward['wpneo_rewards_pladge_amount'] ) ? $reward['wpneo_rewards_pladge_amount'] : 0 ),
						'quantity_type'           => $limit > 0 ? QuantityType::LIMITED : QuantityType::UNLIMITED,
						'quantity_limit'          => $limit > 0 ? $limit : null,
						'time_limit_type'         => TimeLimitType::NO_LIMIT,
						'reward_type'             => RewardType::PHYSICAL_GOODS,
						'estimated_delivery_date' => $this->delivery_date( $reward ),
						'shipping_costs'          => array(
							array(
								'location' => Location::REST_OF_THE_WORLD,
								'cost'     => 0,
							),
						),
						'allow_local_pickup'      => false,
						'items'                   => array(
							array(
								'id'       => $item_ids[ $key ],
								'quantity' => 1,
							),
						),
					)
				);
				$rewards[ $key ] = array(
					'post_type'    => Reward::NAME,
					'post_title'   => $title,
					// Hierarchical: unique among the campaign's rewards, which are new.
					'post_name'    => Post_Writer::slug( $title ),
					'post_content' => $description,
					'post_status'  => Reward::DEFAULT_POST_STATUS,
					'post_author'  => $e['author'],
					'post_parent'  => $e['campaign_id'],
				);
			}
			$names = Post_Writer::unique_slugs(
				Reward::NAME,
				array_map(
					function ( $post ) {
						return array( $post['post_name'], $post['post_parent'] );
					},
					$rewards
				),
				true,
				array_values( $campaign_ids )
			);
			foreach ( $names as $key => $name ) {
				$rewards[ $key ]['post_name'] = $name;
			}
			$reward_ids = Post_Writer::insert( $this->ctx, $rewards );

			$map = array();
			foreach ( $entries as $key => $e ) {
				$reward_id = $reward_ids[ $key ];
				$item_id   = $item_ids[ $key ];
				$dto       = $dtos[ $key ];
				if ( ! empty( $dto->image ) ) {
					$post_meta[] = array( $reward_id, '_thumbnail_id', (int) $dto->image );
				}
				foreach ( $dto->get_meta() as $field => $value ) {
					$post_meta[] = array( $reward_id, Growfund::key( $field ), $value );
				}
				$post_meta[] = array( $reward_id, self::SOURCE_KEY, $key );

				// The reward_info snapshot a pledge of this reward stores, built
				// now so the contributions step needs no reads of these posts.
				$info  = PledgeRewardDTO::from_array(
					array(
						'id'                        => (string) $reward_id,
						'title'                     => $rewards[ $key ]['post_title'],
						'description'               => $rewards[ $key ]['post_content'],
						'image'                     => $dto->image ? (int) $dto->image : null,
						'items'                     => array(
							RewardItemWithQuantityDTO::from_array(
								array(
									'id'          => (string) $item_id,
									'title'       => $items[ $key ]['post_title'],
									'image'       => $dto->image ? (int) $dto->image : null,
									'campaign_id' => (string) $e['campaign_id'],
									'created_at'  => $this->ctx->now(),
									'type'        => RewardItemType::PHYSICAL,
									'quantity'    => 1,
								)
							),
						),
						'amount'                    => (int) $dto->amount,
						'reward_type'               => $dto->reward_type,
						'estimated_delivery_date'   => ! empty( $dto->estimated_delivery_date ) ? $dto->estimated_delivery_date : null,
						'allow_local_pickup'        => false,
						'local_pickup_instructions' => null,
					)
				);
				$map[] = array( $e['product_id'], $e['index'], $reward_id, $item_id, wp_json_encode( $info->to_array() ) );
			}
			return $map;
		}

		/**
		 * WP Crowdfunding campaign updates → Growfund campaign posts.
		 */
		protected function updates( array $campaigns, array $campaign_ids, array &$post_meta ) {
			$posts = array();
			$keys  = array();
			foreach ( $campaigns as $product_id => $c ) {
				$raw = isset( $c['meta']['wpneo_campaign_updates'] ) ? $c['meta']['wpneo_campaign_updates'] : '';
				foreach ( Source::json( $raw ) as $index => $update ) {
					if ( ! is_array( $update ) ) {
						continue;
					}
					$dto = CampaignPostDTO::from_array(
						array(
							'campaign_id' => $campaign_ids[ $product_id ],
							'title'       => isset( $update['title'] ) ? (string) $update['title'] : '',
							'description' => isset( $update['details'] ) ? html_entity_decode( (string) $update['details'], ENT_QUOTES, 'UTF-8' ) : '',
							'created_at'  => ! empty( $update['date'] ) && strtotime( $update['date'] ) ? Growfund::sql_date( $update['date'] ) : $this->ctx->now(),
						)
					);
					$key           = $product_id . ':' . $index;
					$keys[ $key ]  = $key;
					$posts[ $key ] = array(
						'post_type'     => CampaignPost::NAME,
						'post_title'    => $dto->title,
						'post_name'     => Post_Writer::slug( $dto->title ),
						'post_content'  => $dto->description,
						'post_status'   => CampaignPost::DEFAULT_POST_STATUS,
						'post_author'   => (int) $c['product']->post_author,
						'post_parent'   => (int) $dto->campaign_id,
						'post_date'     => Context::to_local( $dto->created_at ),
						'post_date_gmt' => $dto->created_at,
						'ping_status'   => 'closed',
					);
				}
			}
			if ( ! $posts ) {
				return;
			}
			$names = Post_Writer::unique_slugs(
				CampaignPost::NAME,
				array_map(
					function ( $post ) {
						return array( $post['post_name'], $post['post_parent'] );
					},
					$posts
				),
				true,
				array_values( $campaign_ids )
			);
			foreach ( $names as $key => $name ) {
				$posts[ $key ]['post_name'] = $name;
			}
			foreach ( Post_Writer::insert( $this->ctx, $posts ) as $key => $post_id ) {
				$post_meta[] = array( $post_id, self::SOURCE_KEY, $key );
			}
		}

		/**
		 * Copy product categories and tags to the Growfund taxonomies.
		 */
		protected function terms( array $product_ids, array $campaign_ids ) {
			foreach ( array(
				'product_cat' => Category::NAME,
				'product_tag' => Tag::NAME,
			) as $source => $target ) {
				$found = Term_Writer::source_terms( $product_ids, $source );
				if ( ! $found['links'] ) {
					continue;
				}
				$tt    = Term_Writer::resolve( $found['terms'], $target );
				$links = array();
				foreach ( $found['links'] as $product_id => $term_ids ) {
					foreach ( $term_ids as $term_id ) {
						if ( isset( $tt[ $term_id ] ) ) {
							$links[ $campaign_ids[ $product_id ] ][] = $tt[ $term_id ];
						}
					}
				}
				Term_Writer::link( $links );
			}
		}

		/**
		 * The campaign's end date, by its WP Crowdfunding end method: "never end"
		 * and "target goal" campaigns have none; "target date" and "goal and
		 * date" campaigns end on their end date.
		 *
		 * @param array $meta Product meta.
		 * @return string|null Raw end date, or null.
		 */
		public static function end_date( array $meta ) {
			$method = isset( $meta['wpneo_campaign_end_method'] ) ? (string) $meta['wpneo_campaign_end_method'] : '';
			if ( in_array( $method, array( 'never_end', 'target_goal' ), true ) ) {
				return null;
			}
			$end = isset( $meta['_nf_duration_end'] ) ? (string) $meta['_nf_duration_end'] : '';
			return ( '' !== $end && strtotime( $end ) ) ? $end : null;
		}

		/**
		 * Last day of the reward's estimated delivery month.
		 */
		protected function delivery_date( array $reward ) {
			$month = isset( $reward['wpneo_rewards_endmonth'] ) ? ucfirst( strtolower( (string) $reward['wpneo_rewards_endmonth'] ) ) : '';
			$year  = isset( $reward['wpneo_rewards_endyear'] ) ? (string) $reward['wpneo_rewards_endyear'] : '';
			if ( '' === $month || '' === $year ) {
				return null;
			}
			$date = \DateTime::createFromFormat( '!M Y', $month . ' ' . $year );
			return $date ? Growfund::sql_date( $date->format( 'Y-m-t' ), true ) : null;
		}

		/**
		 * Term counts of the Growfund taxonomies, once all campaigns are in.
		 */
		public function complete() {
			Term_Writer::recount( array( Category::NAME, Tag::NAME ), Campaign::NAME );
		}

		public function validate() {
			$problems = array();
			$orphans  = (int) Db::scalar(
				'SELECT COUNT(*) FROM ' . Id_Map::table() . ' m LEFT JOIN ' . Db::table( 'posts' ) . ' p ON p.ID = m.target_id AND p.post_type = :type
				WHERE m.entity = :entity AND p.ID IS NULL',
				array(
					'type'   => Campaign::NAME,
					'entity' => Id_Map::CAMPAIGN,
				)
			);
			if ( $orphans ) {
				/* translators: %d: number of campaigns */
				$problems[] = sprintf( __( '%d migrated campaigns are missing in Growfund.', 'wp-crowdfunding' ), $orphans );
			}
			$progress = $this->ctx->job->step( $this->key() );
			if ( Id_Map::count( Id_Map::CAMPAIGN ) !== (int) $progress['migrated'] ) {
				$problems[] = __( 'The number of migrated campaigns does not match the campaigns recorded by the migration.', 'wp-crowdfunding' );
			}
			return $problems;
		}

		public function verification() {
			$progress = $this->ctx->job->step( $this->key() );
			return array(
				'label'    => $this->label(),
				'source'   => Source::count_campaigns(),
				'migrated' => Id_Map::count( Id_Map::CAMPAIGN ),
				'skipped'  => (int) $progress['skipped'],
			);
		}
	}
}
