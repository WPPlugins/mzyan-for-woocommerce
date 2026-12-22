<?php
/**
 * Links WooCommerce products to Mzyan articles by SKU.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the Mzyan article whose reference (or barcode) is the product's SKU, so that invoice lines are linked to it
 * and Mzyan's stock follows the sales. Optionally creates the missing article.
 */
final class Product_Resolver {

	const META = '_mzyan_wc_article';

	const FOUND_TTL = DAY_IN_SECONDS;

	const MISSING_TTL = HOUR_IN_SECONDS;

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $api;

	/**
	 * Connection details.
	 *
	 * @var array<string, mixed>
	 */
	private $connection;

	/**
	 * Articles already looked up during this request.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $seen = array();

	/**
	 * Constructor.
	 *
	 * @param Api_Client           $api        API client.
	 * @param array<string, mixed> $connection Connection details.
	 */
	public function __construct( Api_Client $api, array $connection ) {
		$this->api        = $api;
		$this->connection = $connection;
	}

	/**
	 * Mzyan article of a product.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array{id: string|null, reference: string, tva_rate: int|null}
	 * @throws Api_Error When Mzyan refuses the lookup.
	 */
	public function resolve( \WC_Product $product ) {
		$sku  = trim( (string) $product->get_sku() );
		$none = array(
			'id'        => null,
			'reference' => $sku,
			'tva_rate'  => null,
		);

		if ( '' === $sku || ! Settings::enabled( 'link_products' ) ) {
			return $none;
		}

		$product_id = $product->get_id();
		if ( isset( $this->seen[ $product_id ] ) ) {
			return $this->seen[ $product_id ];
		}

		$org    = (string) $this->connection['id'];
		$cached = $product->get_meta( self::META, true );
		$cached = is_array( $cached ) && isset( $cached[ $org ] ) && is_array( $cached[ $org ] ) ? $cached[ $org ] : null;

		if ( $cached && isset( $cached['sku'], $cached['at'] ) && $cached['sku'] === $sku ) {
			$ttl = empty( $cached['id'] ) ? self::MISSING_TTL : self::FOUND_TTL;
			if ( ( time() - (int) $cached['at'] ) < $ttl ) {
				$this->seen[ $product_id ] = array(
					'id'        => empty( $cached['id'] ) ? null : (string) $cached['id'],
					'reference' => $sku,
					'tva_rate'  => isset( $cached['tva'] ) ? (int) $cached['tva'] : null,
				);

				return $this->seen[ $product_id ];
			}
		}

		$article = $this->find( $sku );
		if ( null === $article && Settings::enabled( 'create_products' ) ) {
			$article = $this->create( $product, $sku );
		}

		$result = array(
			'id'        => $article ? (string) $article['id'] : null,
			'reference' => $sku,
			'tva_rate'  => $article && isset( $article['tva_rate'] ) ? (int) $article['tva_rate'] : null,
		);

		$this->remember( $product, $org, $sku, $result );
		$this->seen[ $product_id ] = $result;

		return $result;
	}

	/**
	 * VAT rate of the product's article in Mzyan, when it has one.
	 *
	 * @param \WC_Product $product Product.
	 * @return int|null
	 */
	public function tva_rate( \WC_Product $product ) {
		try {
			$found = $this->resolve( $product );
		} catch ( Api_Error $error ) {
			return null;
		}

		return $found['tva_rate'];
	}

	/**
	 * Forgets the article of a product (it was archived in Mzyan, for instance).
	 *
	 * @param \WC_Product $product Product.
	 * @return void
	 */
	public function forget( \WC_Product $product ) {
		$org    = (string) $this->connection['id'];
		$cached = $product->get_meta( self::META, true );
		if ( is_array( $cached ) && isset( $cached[ $org ] ) ) {
			unset( $cached[ $org ] );
			$product->update_meta_data( self::META, $cached );
			$product->save_meta_data();
		}
		unset( $this->seen[ $product->get_id() ] );
	}

	/**
	 * Article whose reference, or else barcode, is exactly the SKU.
	 *
	 * @param string $sku SKU.
	 * @return array<string, mixed>|null
	 * @throws Api_Error When Mzyan refuses.
	 */
	private function find( $sku ) {
		$response = $this->api->get(
			'/products',
			array(
				'code'  => mb_substr( $sku, 0, 64 ),
				'limit' => 10,
			)
		);
		$rows     = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
		$best     = null;

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || ! empty( $row['archived'] ) || ( isset( $row['is_active'] ) && ! $row['is_active'] ) ) {
				continue;
			}
			if ( isset( $row['reference'] ) && 0 === strcasecmp( (string) $row['reference'], $sku ) ) {
				return $row;
			}
			if ( null === $best && isset( $row['barcode'] ) && (string) $row['barcode'] === $sku ) {
				$best = $row;
			}
		}

		return $best;
	}

	/**
	 * Creates the article of a product.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $sku     SKU.
	 * @return array<string, mixed>|null
	 */
	private function create( \WC_Product $product, $sku ) {
		$name = Invoice_Builder::plain_text( $product->get_name() );
		if ( mb_strlen( $sku ) > 40 || mb_strlen( $name ) < 2 ) {
			return null;
		}

		$body = array(
			'type'               => $product->is_virtual() || $product->is_downloadable() ? 'service' : 'bien',
			'unit'               => 'unite',
			'reference'          => $sku,
			'name'               => mb_substr( $name, 0, 190 ),
			'currency'           => strtoupper( get_woocommerce_currency() ),
			'unit_price'         => Amounts::decimal( Amounts::to_minor( (float) $product->get_regular_price() ) ),
			'price_includes_tax' => ! wc_tax_enabled() || wc_prices_include_tax(),
			'track_stock'        => false,
		);

		$rate = $this->rate_of_tax_class( $product->get_tax_class() );
		if ( null !== $rate ) {
			$body['tva_rate'] = $rate;
		}

		try {
			$response = $this->api->post( '/products', $body, Keys::for_step( 'article', $product->get_id(), $body ) );
		} catch ( Api_Error $error ) {
			// A refused article is not a reason to refuse the invoice: its line simply stays without an article.
			Logger::warning( sprintf( 'Product %d: Mzyan refused to create the article (%s).', $product->get_id(), $error->full_message() ) );

			return null;
		}

		return isset( $response['data']['id'] ) ? $response['data'] : null;
	}

	/**
	 * VAT rate (basis points) of a WooCommerce tax class in the shop's country, when there is exactly one.
	 *
	 * @param string $tax_class Tax class slug.
	 * @return int|null
	 */
	private function rate_of_tax_class( $tax_class ) {
		if ( ! wc_tax_enabled() || ! function_exists( 'WC' ) || ! WC()->countries ) {
			return null;
		}

		$rates = \WC_Tax::find_rates(
			array(
				'country'   => WC()->countries->get_base_country(),
				'state'     => WC()->countries->get_base_state(),
				'postcode'  => WC()->countries->get_base_postcode(),
				'city'      => WC()->countries->get_base_city(),
				'tax_class' => $tax_class,
			)
		);

		if ( 1 !== count( $rates ) ) {
			return 0 === count( $rates ) ? 0 : null;
		}

		$rate = reset( $rates );

		return (int) round( (float) $rate['rate'] * 100 );
	}

	/**
	 * Remembers the article found (or not) for a product.
	 *
	 * @param \WC_Product          $product Product.
	 * @param string               $org     Business id.
	 * @param string               $sku     SKU.
	 * @param array<string, mixed> $result  Lookup result.
	 * @return void
	 */
	private function remember( \WC_Product $product, $org, $sku, array $result ) {
		$cached         = $product->get_meta( self::META, true );
		$cached         = is_array( $cached ) ? $cached : array();
		$cached[ $org ] = array(
			'id'  => $result['id'],
			'sku' => $sku,
			'tva' => $result['tva_rate'],
			'at'  => time(),
		);
		$product->update_meta_data( self::META, $cached );
		$product->save_meta_data();
	}
}
