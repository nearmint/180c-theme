<?php
/**
 * Loop Add to Cart — surcharge 180°C.
 *
 * Bouton via .btn .btn--primary du design system.
 *
 * @see         https://woocommerce.com/document/template-structure/
 * @package     WooCommerce\Templates
 * @version     11.4.0
 */

defined( 'ABSPATH' ) || exit;

global $product;

$args = $args ?? array();

// Données préparées par woocommerce_template_loop_add_to_cart() (core 11.4.0) ;
// repli pour un appel direct du template.
$button_data = $button_data ?? array(
	'url'      => $product->add_to_cart_url(),
	'text'     => $product->add_to_cart_text(),
	'quantity' => $args['quantity'] ?? 1,
);
unset( $args['button_data'] );

$aria_describedby = isset( $args['aria-describedby_text'] )
	? sprintf( 'aria-describedby="woocommerce_loop_add_to_cart_link_describedby_%s"', esc_attr( $product->get_id() ) )
	: '';

// Classe de base Woo + classes design system.
$base_class = isset( $args['class'] ) ? $args['class'] : 'button';
$btn_class  = $base_class . ' btn btn--primary';

echo apply_filters( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	'woocommerce_loop_add_to_cart_link',
	sprintf(
		'<a href="%s" %s data-quantity="%s" class="%s" %s>%s</a>',
		esc_url( $button_data['url'] ),
		$aria_describedby,
		esc_attr( $button_data['quantity'] ),
		esc_attr( $btn_class ),
		isset( $args['attributes'] ) ? wc_implode_html_attributes( $args['attributes'] ) : '',
		esc_html( $button_data['text'] )
	),
	$product,
	$args
);
?>
<?php if ( isset( $args['aria-describedby_text'] ) ) : ?>
	<span
		id="woocommerce_loop_add_to_cart_link_describedby_<?php echo esc_attr( $product->get_id() ); ?>"
		class="screen-reader-text"
	>
		<?php echo esc_html( $args['aria-describedby_text'] ); ?>
	</span>
<?php endif; ?>
