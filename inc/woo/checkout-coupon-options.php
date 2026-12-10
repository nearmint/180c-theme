<?php
/**
 * Code promo au checkout — page d'options « Code promo » (Marketing).
 *
 * Chargée en administration uniquement (cf. inc/bootstrap.php). Le front n'a
 * besoin ni de la page ni de ses hooks : `_180c_checkout_coupon_enabled()`
 * (inc/checkout.php) lit la valeur par `get_field( …, 'option' )` dans
 * `wp_options`, sans que la page soit enregistrée.
 *
 * Un seul champ : l'interrupteur `checkout_coupon_enabled` (groupe ACF
 * `group_180c_checkout_coupon`). Il ne pilote que l'affichage de l'accordéon
 * « Vous avez un code ? » sur la page commande ; l'activation des codes promo
 * eux-mêmes reste le réglage WooCommerce natif (`wc_coupons_enabled()`).
 *
 * Pas de purge de cache à l'enregistrement, contrairement au « Sondage » : la
 * page commande n'est jamais servie depuis le cache de pages (WooCommerce pose
 * `DONOTCACHEPAGE` sur panier, commande et compte).
 *
 * @package 180c
 */

defined( 'ABSPATH' ) || exit;

/** Slug de la page d'options. Référencé par la localisation du groupe ACF. */
const _180C_CHECKOUT_COUPON_PAGE_SLUG = '180c-checkout-coupon';

/**
 * Enregistre la sous-page d'options « Code promo ».
 *
 * Déclarée sous Apparence, puis déplacée sous Marketing en dernière position
 * par `inc/admin-menu.php` — même raison que « Sondage » (cf.
 * inc/survey/options-page.php) : déclarée d'emblée sous Marketing, elle
 * tomberait sous le tri alphabétique de `Marketing::reorder_marketing_submenu`,
 * en concurrence de priorité avec ACF.
 *
 * Capability `manage_woocommerce` et non `edit_theme_options` : c'est celle
 * qu'exige le parent « Marketing », et le réglage pilote un comportement de
 * WooCommerce. Entrée et parent demandent ainsi le même droit — pas de profil
 * qui verrait l'un sans pouvoir atteindre l'autre. Administrateurs et
 * gestionnaires de boutique la détiennent.
 *
 * `page_title` et `menu_title` sont tenus identiques : ACF rend son propre
 * `page_title`, hors de portée de `$submenu`.
 */
add_action(
	'acf/init',
	function () {
		if ( ! function_exists( 'acf_add_options_sub_page' ) ) {
			return;
		}

		acf_add_options_sub_page(
			array(
				'page_title'  => __( 'Code promo', '180c' ),
				'menu_title'  => __( 'Code promo', '180c' ),
				'menu_slug'   => _180C_CHECKOUT_COUPON_PAGE_SLUG,
				'parent_slug' => 'themes.php',
				'capability'  => 'manage_woocommerce',
				'position'    => false,
			)
		);
	}
);

/**
 * Signale un interrupteur sans effet : affichage activé alors que les codes
 * promo sont désactivés dans WooCommerce.
 *
 * Le gabarit `woocommerce/checkout/form-coupon.php` garde `wc_coupons_enabled()`
 * en tête : dans cet état, rien ne s'affiche sur la page commande. La notice
 * décrit un état, elle reste affichée tant qu'il dure.
 *
 * @return void
 */
function _180c_checkout_coupon_admin_notices(): void {
	$screen = get_current_screen();

	if ( ! $screen || false === strpos( (string) $screen->id, _180C_CHECKOUT_COUPON_PAGE_SLUG ) ) {
		return;
	}

	if ( ! function_exists( '_180c_checkout_coupon_enabled' ) || ! function_exists( 'wc_coupons_enabled' ) ) {
		return;
	}

	if ( _180c_checkout_coupon_enabled() && ! wc_coupons_enabled() ) {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Le champ est activé, mais les codes promo sont désactivés dans WooCommerce (Réglages > Général > « Activer l\'utilisation des codes promo ») : rien ne s\'affiche sur la page commande.', '180c' )
		);
	}
}
add_action( 'admin_notices', '_180c_checkout_coupon_admin_notices' );
