<?php
/**
 * Crowdfunding products → Growfund campaigns (with categories, tags,
 * rewards, reward items and campaign updates).
 *
 * The product is only read. A new growfund_campaign post is created and the
 * pair is recorded in the ID map.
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
use Growfund\DTO\Campaign\UpdateCampaignDTO;
use Growfund\DTO\CampaignPost\CampaignPostDTO;
use Growfund\DTO\RewardDTO;
use Growfund\DTO\RewardItemDTO;
use Growfund\PostTypes\Campaign;
use Growfund\PostTypes\CampaignPost;
use Growfund\PostTypes\Reward;
use Growfund\PostTypes\RewardItem;
use Growfund\Supports\Location;
use Growfund\Supports\PostMeta;
use Growfund\Taxonomies\Category;
use Growfund\Taxonomies\Tag;
use WPCF\Growfund_Migration\Growfund;
use WPCF\Growfund_Migration\Id_Map;
use WPCF\Growfund_Migration\Source;
use WPCF\Growfund_Migration\Users;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Steps\Campaign_Step' ) ) {

	class Campaign_Step extends Abstract_Step {

		public function key() {
			return 'campaigns';
		}

		public function label() {
			return __( 'Campaigns', 'wp-crowdfunding' );
		}

		public function batch_size() {
			return 10;
		}

		public function count_total() {
			return Source::count_campaigns();
		}

		public function fetch_ids( $cursor, $limit ) {
			return Source::campaign_ids( $cursor, $limit );
		}

		public function map_keys() {
			return array( 'campaign', 'campaign' );
		}

		public function count_migrated() {
			return Id_Map::count( 'campaign', 'campaign' );
		}

		public function process( $product_id ) {
			if ( Id_Map::get( 'campaign', $product_id, 'campaign' ) ) {
				return self::RESULT_SKIPPED;
			}

			$product = get_post( $product_id );
			if ( ! $product || 'product' !== $product->post_type ) {
				return self::RESULT_SKIPPED;
			}

			$status    = $this->status( $product );
			$author_id = (int) $product->post_author;
			$dto       = $this->campaign_dto( $product, $status, $author_id );

			// The campaign post, built from the prepared UpdateCampaignDTO.
			$campaign_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'         => Campaign::NAME,
						'post_title'        => $dto->title,
						'post_name'         => $dto->slug,
						'post_content'      => $dto->description,
						'post_status'       => CampaignStatus::TRASHED === $dto->status ? 'trash' : Campaign::DEFAULT_POST_STATUS,
						'post_author'       => $author_id,
						'post_date'         => $product->post_date,
						'post_date_gmt'     => $product->post_date_gmt,
						'post_modified'     => $product->post_modified,
						'post_modified_gmt' => $product->post_modified_gmt,
						'comment_status'    => 'open',
						'ping_status'       => 'closed',
					)
				),
				true
			);

			if ( is_wp_error( $campaign_id ) ) {
				throw new \RuntimeException( esc_html($campaign_id->get_error_message()) );
			}
			$campaign_id = (int) $campaign_id;
			$dto->id     = $campaign_id;

			add_post_meta( $campaign_id, '_wpcf_source_id', $product_id, true );
			Id_Map::add( 'campaign', $product_id, 'campaign', $campaign_id );

			PostMeta::update_many( $campaign_id, $this->filled_meta( $dto ) );

			// Not part of UpdateCampaignDTO; Growfund keeps it as its own meta flag.
			if ( CampaignStatus::COMPLETED === $dto->status ) {
				PostMeta::update( $campaign_id, 'is_ended', true );
			}

			$this->copy_terms( $product_id, $campaign_id );

			if ( ! $this->is_donation_mode() ) {
				$this->create_rewards( $product_id, $campaign_id, $author_id );
			}

			$this->create_updates( $product_id, $campaign_id, $author_id );

			if ( $author_id ) {
				Users::make_fundraiser( $author_id );
			}

			return self::RESULT_MIGRATED;
		}

		/**
		 * Growfund campaign status (stored in meta, not in post_status).
		 */
		protected function status( \WP_Post $product ) {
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

			$end = get_post_meta( $product->ID, '_nf_duration_end', true );
			if ( CampaignStatus::PUBLISHED === $status && ! empty( $end ) && strtotime( $end ) && strtotime( $end ) < time() ) {
				return CampaignStatus::COMPLETED;
			}
			return $status;
		}

		/**
		 * The campaign, prepared as Growfund's UpdateCampaignDTO.
		 *
		 * @return UpdateCampaignDTO
		 */
		protected function campaign_dto( \WP_Post $product, $status, $author_id ) {
			$id = $product->ID;

			$images = array_filter( array_map( 'absint', explode( ',', (string) get_post_meta( $id, '_product_image_gallery', true ) ) ) );
			$thumb  = (int) get_post_thumbnail_id( $id );
			if ( $thumb ) {
				array_unshift( $images, $thumb );
			}
			$images = array_values( array_unique( $images ) );

			$video = (string) get_post_meta( $id, 'wpneo_funding_video', true );

			$start = (string) get_post_meta( $id, '_nf_duration_start', true );
			$start = ( '' !== $start && strtotime( $start ) ) ? $start : $product->post_date_gmt;
			$end   = (string) get_post_meta( $id, '_nf_duration_end', true );

			$min = Growfund::cents( get_post_meta( $id, 'wpneo_funding_minimum_price', true ) );
			$max = Growfund::cents( get_post_meta( $id, 'wpneo_funding_maximum_price', true ) );

			$data = array(
				'title'                  => $product->post_title,
				'slug'                   => $product->post_name,
				'description'            => '' !== trim( (string) $product->post_excerpt ) ? wpautop( $product->post_excerpt ) : wpautop( $product->post_content ),
				'fundraiser_id'          => $author_id,
				'story'                  => wpautop( $product->post_content ),
				'images'                 => $images,
				'video'                  => '' !== $video ? array(
					'id'  => wp_generate_uuid4(),
					'url' => $video,
				) : null,
				'is_featured'            => false,
				'start_date'             => Growfund::sql_date( $start ),
				'end_date'               => ( '' !== $end && strtotime( $end ) ) ? Growfund::sql_date( $end ) : null,
				'location'               => (string) get_post_meta( $id, '_nf_location', true ),
				'show_collaborator_list' => filter_var( get_post_meta( $id, 'wpneo_show_contributor_table', true ), FILTER_VALIDATE_BOOLEAN ),
				'status'                 => $status,
				'has_goal'               => true,
				'goal_type'              => GoalType::RAISED_AMOUNT,
				'goal_amount'            => Growfund::cents( get_post_meta( $id, '_nf_funding_goal', true ) ),
				'reaching_action'        => ReachingAction::CLOSE,
			);

			if ( $this->is_donation_mode() ) {
				$options  = array_values( array_filter( array_map( 'trim', explode( ',', (string) get_post_meta( $id, 'wpcf_predefined_pledge_amount', true ) ) ), 'strlen' ) );
				$suggest  = array();
				foreach ( $options as $index => $amount ) {
					$suggest[] = array(
						'amount'     => Growfund::cents( $amount ),
						'is_default' => 0 === $index,
					);
				}
				$data['suggested_options']     = $suggest;
				$data['allow_custom_donation'] = ! empty( $min ) && ! empty( $max );
				$data['suggested_option_type'] = SuggestedOptionType::AMOUNT_ONLY;
				$data['min_donation_amount']   = $min;
				$data['max_donation_amount']   = $max;
				$data['has_tribute']           = false;
			} else {
				$data['appreciation_type']           = AppreciationType::GOODIES;
				$data['allow_pledge_without_reward'] = ! empty( $min ) && ! empty( $max );
				$data['min_pledge_amount']           = $min;
				$data['max_pledge_amount']           = $max;
			}

			return UpdateCampaignDTO::from_array( $data );
		}

		/**
		 * The DTO's meta fields (as CampaignService::update() selects them),
		 * leaving out the ones WP Crowdfunding has no value for so Growfund's
		 * defaults still apply.
		 *
		 * @param UpdateCampaignDTO $dto Campaign.
		 * @return array
		 */
		protected function filled_meta( UpdateCampaignDTO $dto ) {
			return array_filter(
				$dto->get_meta( array( 'collaborators' ) ),
				function ( $value ) {
					return null !== $value;
				}
			);
		}

		protected function copy_terms( $product_id, $campaign_id ) {
			$categories = wp_get_object_terms( $product_id, 'product_cat' );
			if ( ! is_wp_error( $categories ) && $categories ) {
				$term_ids = array();
				// Parents first, so a child can be created under its new parent.
				usort(
					$categories,
					function ( $a, $b ) {
						return (int) $a->parent - (int) $b->parent;
					}
				);
				$by_source = array();
				foreach ( $categories as $category ) {
					$parent = 0;
					if ( $category->parent ) {
						if ( isset( $by_source[ $category->parent ] ) ) {
							$parent = $by_source[ $category->parent ];
						} else {
							$source_parent = get_term( $category->parent, 'product_cat' );
							if ( $source_parent && ! is_wp_error( $source_parent ) ) {
								$parent = $this->term( $source_parent->name, Category::NAME, 0 );
							}
						}
					}
					$term_id                       = $this->term( $category->name, Category::NAME, $parent );
					$by_source[ $category->term_id ] = $term_id;
					$term_ids[]                    = $term_id;
				}
				wp_set_object_terms( $campaign_id, array_values( array_unique( $term_ids ) ), Category::NAME );
			}

			$tags = wp_get_object_terms( $product_id, 'product_tag' );
			if ( ! is_wp_error( $tags ) && $tags ) {
				$term_ids = array();
				foreach ( $tags as $tag ) {
					$term_ids[] = $this->term( $tag->name, Tag::NAME, 0 );
				}
				wp_set_object_terms( $campaign_id, $term_ids, Tag::NAME );
			}
		}

		/**
		 * Find or create a Growfund term by name.
		 *
		 * @throws \RuntimeException When the term cannot be created.
		 */
		protected function term( $name, $taxonomy, $parent ) {
			$existing = get_term_by( 'name', $name, $taxonomy );
			if ( $existing ) {
				return (int) $existing->term_id;
			}
			$created = wp_insert_term( $name, $taxonomy, array( 'parent' => (int) $parent ) );
			if ( is_wp_error( $created ) ) {
				$term_id = $created->get_error_data( 'term_exists' );
				if ( $term_id ) {
					return (int) $term_id;
				}
				throw new \RuntimeException( esc_html($created->get_error_message()) );
			}
			return (int) $created['term_id'];
		}

		/**
		 * Each WP Crowdfunding reward becomes a Growfund reward item plus a
		 * reward, each prepared as its DTO (RewardItemDTO, RewardDTO) and then
		 * written as a post with its meta.
		 */
		protected function create_rewards( $product_id, $campaign_id, $author_id ) {
			foreach ( Source::rewards( $product_id ) as $index => $reward ) {
				$image       = isset( $reward['wpneo_rewards_image_field'] ) ? absint( $reward['wpneo_rewards_image_field'] ) : 0;
				$description = isset( $reward['wpneo_rewards_description'] ) ? (string) $reward['wpneo_rewards_description'] : '';
				$title       = sprintf( 'Reward %d', $index + 1 );
				$limit       = isset( $reward['wpneo_rewards_item_limit'] ) ? absint( $reward['wpneo_rewards_item_limit'] ) : 0;

				$item = RewardItemDTO::from_array(
					array(
						'title'       => $title,
						'image'       => $image ? $image : null,
						'campaign_id' => $campaign_id,
						'type'        => RewardItemType::PHYSICAL,
					)
				);
				$item->id = $this->insert_reward_item( $item, $author_id );

				$dto = RewardDTO::from_array(
					array(
						'campaign_id'             => $campaign_id,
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
								'id'       => $item->id,
								'quantity' => 1,
							),
						),
					)
				);
				$reward_id = $this->insert_reward( $dto, $author_id );

				$source_key = $product_id . ':' . $index;
				add_post_meta( $reward_id, '_wpcf_source_id', $source_key, true );
				Id_Map::add( 'reward', $source_key, 'reward', $reward_id );
				Id_Map::add( 'reward', $source_key, 'reward_item', $item->id );
			}
		}

		/**
		 * Write a RewardItemDTO as a growfund_reward_item post.
		 *
		 * @return int Post ID.
		 * @throws \RuntimeException When the post cannot be created.
		 */
		protected function insert_reward_item( RewardItemDTO $dto, $author_id ) {
			$post_id = $this->insert_post(
				array(
					'post_type'   => RewardItem::NAME,
					'post_title'  => $dto->title,
					'post_status' => RewardItem::DEFAULT_POST_STATUS,
					'post_author' => (int) $author_id,
					'post_parent' => (int) $dto->campaign_id,
				)
			);
			if ( ! empty( $dto->image ) ) {
				set_post_thumbnail( $post_id, (int) $dto->image );
			}
			PostMeta::add( $post_id, 'type', $dto->type );
			return $post_id;
		}

		/**
		 * Write a RewardDTO as a growfund_reward post; its meta is the DTO's
		 * get_meta() (everything but the post's own fields).
		 *
		 * @return int Post ID.
		 * @throws \RuntimeException When the post cannot be created.
		 */
		protected function insert_reward( RewardDTO $dto, $author_id ) {
			$post_id = $this->insert_post(
				array(
					'post_type'    => Reward::NAME,
					'post_title'   => $dto->title,
					'post_content' => (string) $dto->description,
					'post_status'  => Reward::DEFAULT_POST_STATUS,
					'post_author'  => (int) $author_id,
					'post_parent'  => (int) $dto->campaign_id,
				)
			);
			if ( ! empty( $dto->image ) ) {
				set_post_thumbnail( $post_id, (int) $dto->image );
			}
			PostMeta::add_many( $post_id, $dto->get_meta() );
			return $post_id;
		}

		/**
		 * @throws \RuntimeException When the post cannot be created.
		 */
		protected function insert_post( array $post ) {
			$post_id = wp_insert_post( wp_slash( $post ), true );
			if ( is_wp_error( $post_id ) ) {
				throw new \RuntimeException( esc_html($post_id->get_error_message()) );
			}
			return (int) $post_id;
		}

		protected function create_updates( $product_id, $campaign_id, $author_id ) {
			$updates = Source::json( get_post_meta( $product_id, 'wpneo_campaign_updates', true ) );
			foreach ( $updates as $index => $update ) {
				if ( ! is_array( $update ) ) {
					continue;
				}
				$post = CampaignPostDTO::from_array(
					array(
						'campaign_id' => $campaign_id,
						'title'       => isset( $update['title'] ) ? (string) $update['title'] : '',
						'description' => isset( $update['details'] ) ? html_entity_decode( (string) $update['details'], ENT_QUOTES, 'UTF-8' ) : '',
						'created_at'  => ! empty( $update['date'] ) && strtotime( $update['date'] ) ? Growfund::sql_date( $update['date'] ) : Growfund::now(),
					)
				);

				$post_id = wp_insert_post(
					wp_slash(
						array(
							'post_type'     => CampaignPost::NAME,
							'post_title'    => $post->title,
							'post_content'  => $post->description,
							'post_status'   => CampaignPost::DEFAULT_POST_STATUS,
							'post_author'   => $author_id,
							'post_parent'   => (int) $post->campaign_id,
							'post_date'     => get_date_from_gmt( $post->created_at ),
							'post_date_gmt' => $post->created_at,
							'ping_status'   => 'closed',
						)
					),
					true
				);
				if ( is_wp_error( $post_id ) ) {
					throw new \RuntimeException( esc_html($post_id->get_error_message()) );
				}
				$source_key = $product_id . ':' . $index;
				add_post_meta( $post_id, '_wpcf_source_id', $source_key, true );
				Id_Map::add( 'update', $source_key, 'campaign_post', $post_id );
			}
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
			$date = \DateTime::createFromFormat( 'M Y', $month . ' ' . $year );
			return $date ? Growfund::sql_date( $date->format( 'Y-m-t' ), true ) : null;
		}
	}
}
