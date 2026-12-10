<?php
/**
 * ISBN dans les exports de commandes — WooCommerce Customer/Order/Coupon Export.
 *
 * Le plugin d'export de commandes n'exporte pas le catalogue produits :
 * l'ISBN doit donc apparaître au niveau des LIGNES ARTICLES des exports de
 * commandes. Trois formats CSV sont couverts, et eux seuls : les deux
 * formats par défaut ci-dessous, et le format personnalisé (plus bas) :
 *
 *  - `default_one_row_per_item` (une ligne par article) → colonne `item_isbn`,
 *    insérée juste après `item_sku` ;
 *  - `default` (une ligne par commande) → colonne `line_items_isbn`, insérée
 *    juste après `line_items`. Les ISBN y sont concaténés par `;` dans l'ordre
 *    des lignes articles, les valeurs vides étant omises et les doublons
 *    conservés. Le contenu natif de `line_items` n'est PAS touché.
 *
 * Le format personnalisé (`custom`) reçoit lui aussi la colonne, à la même
 * règle de placement : `item_isbn` après `item_sku`, à défaut après
 * `item_name` ; `line_items_isbn` après `line_items`. À défaut de colonne de
 * référence, elle va en fin de ligne. Elle n'est jamais ajoutée deux fois, et
 * elle est remplie même si l'opérateur ne l'a pas mise dans son mapping.
 *
 * Ce choix remplace le précédent, qui laissait le format personnalisé intact
 * et attendait que l'opérateur ajoute la colonne lui-même dans le builder.
 * C'est devenu impossible : le format personnalisé en production date d'un
 * ancien schéma, que le builder de la version 5.7 n'arrive plus à relire. Son
 * écran d'édition s'ouvre avec un mapping vide, et la liste des formats
 * affiche « - » pour le type comme pour les lignes. L'ISBN avait donc disparu
 * de cet export sans aucun moyen de le rétablir depuis l'administration. Le
 * reconstruire à la main ferait perdre son mapping, alors que l'ajout par le
 * code n'oblige à reconfigurer personne.
 *
 * Il est probable, mais NON VÉRIFIÉ, que ce même format n'ait pas non plus
 * de `row_type` dans sa définition, alors que le plugin en sort une ligne par
 * article. Le type de ligne n'est donc pas lu dans la seule définition
 * (cf. `_180c_export_isbn_row_type()`) : en-têtes, il est déduit des clés
 * `item_*` présentes ; lignes, il est établi par le filtre que le plugin
 * appelle et par la forme des données qu'il transmet. Le code fonctionne que
 * la clé soit présente ou absente. Le test en production du 10/12/2026 l'a
 * confirmé : 28 colonnes, `item_isbn` juste après `item_name`, ISBN rempli
 * sur 35 lignes livres sur 35.
 *
 * Aucun format enregistré n'est modifié, aucune option n'est écrite : tout
 * se passe à l'export.
 *
 * Hors périmètre, et inatteignable par construction : le XML (générateur et
 * filtres entièrement disjoints, préfixe `wc_customer_order_export_xml_`), les
 * formats `import` et `legacy_*`, les exports clients et coupons.
 *
 * ⚠ Le filtre `wc_customer_order_export_csv_order_line_item` — point d'accroche
 * en apparence naturel pour un ISBN de ligne — est délibérément ÉCARTÉ : en
 * mode « une ligne par commande », son retour est ensuite agrégé par
 * `pipe_delimit_item()` dans la colonne `line_items`, dont le contenu doit
 * rester intact. Les deux filtres de LIGNE sont utilisés à la place.
 *
 * @package 180c
 */

defined( 'ABSPATH' ) || exit;

/**
 * Clé de colonne pour le format « une ligne par article ».
 *
 * La convention du plugin veut que la clé serve aussi de libellé d'en-tête
 * (`item_sku => item_sku`, `line_items => line_items`).
 */
define( '_180C_EXPORT_ISBN_COLUMN_ITEM', 'item_isbn' );

/**
 * Clé de colonne pour le format « une ligne par commande ».
 */
define( '_180C_EXPORT_ISBN_COLUMN_ORDER', 'line_items_isbn' );

/**
 * Séparateur des ISBN agrégés dans la colonne « une ligne par commande ».
 *
 * Identique à celui que le plugin emploie pour `line_items`, `tax_items`,
 * `coupon_items` et consorts en mode `pipe_delimited`.
 */
define( '_180C_EXPORT_ISBN_SEPARATOR', ';' );


/**
 * Résout l'ISBN d'une ligne de commande.
 *
 * Source : le champ WooCommerce natif « GTIN, UPC, EAN ou ISBN »
 * (`_global_unique_id`, WooCommerce ≥ 9.2), lu sur le produit de la ligne.
 *
 * Repli sur le parent : `WC_Product_Variation` surcharge `get_sku()` pour
 * hériter de la valeur du parent, mais PAS `get_global_unique_id()` — une
 * variation sans ISBN propre rendrait donc une chaîne vide alors que son
 * parent en porte un. Le repli est explicite ici pour cette raison.
 *
 * La valeur est rendue BRUTE, au `trim()` près : ni normalisation (tirets,
 * espaces), ni validation de la clé de contrôle ISBN. C'est un arbitrage —
 * l'export doit refléter la donnée saisie, pas la corriger.
 *
 * @param WC_Order_Item_Product $item Ligne article de la commande.
 * @return string ISBN, ou chaîne vide si la ligne n'en porte aucun
 *                (produit sans ISBN, produit supprimé ou introuvable).
 */
function _180c_get_item_isbn( WC_Order_Item_Product $item ): string {

	$product = $item->get_product();

	// `get_product()` rend `false` si le produit a été supprimé depuis la commande.
	if ( ! $product instanceof WC_Product ) {
		return '';
	}

	// Garde de version : le champ est natif depuis WooCommerce 9.2 seulement.
	if ( ! method_exists( $product, 'get_global_unique_id' ) ) {
		return '';
	}

	$isbn = trim( (string) $product->get_global_unique_id() );

	if ( '' !== $isbn ) {
		return $isbn;
	}

	$parent_id = $product->get_parent_id();

	if ( $parent_id <= 0 ) {
		return '';
	}

	$parent = wc_get_product( $parent_id );

	if ( ! $parent instanceof WC_Product || ! method_exists( $parent, 'get_global_unique_id' ) ) {
		return '';
	}

	return trim( (string) $parent->get_global_unique_id() );
}


/**
 * Rend le type de ligne attendu pour le format en cours d'export.
 *
 * Ne sert qu'aux EN-TÊTES : le filtre d'en-têtes passe avant toute ligne, il
 * faut donc prévoir le type. Les filtres de ligne, eux, l'établissent d'après
 * ce que le plugin fait réellement (cf. `_180c_export_isbn_is_row_list()`).
 *
 * 1. `row_type` de la définition du format, s'il vaut `item` ou `order` :
 *    c'est la clé que le générateur consulte. Les formats par défaut la
 *    portent toujours, et s'arrêtent donc ici.
 * 2. À défaut, présence d'une clé `item_*` dans les en-têtes : ces colonnes
 *    ne sont remplies par le plugin qu'en mode « une ligne par article ».
 *    Ce cas viserait le format personnalisé de production, dont l'absence
 *    de `row_type` est probable mais non vérifiée. Avec ou sans la clé, ce
 *    format reçoit `item_isbn` au même endroit.
 * 3. Sinon, `order`.
 *
 * @param object $generator Instance du générateur d'export (propriétés publiques).
 * @param array  $headers   En-têtes au format `clé => libellé`, s'ils sont connus.
 * @return string `item` (une ligne par article) ou `order` (une ligne par commande).
 */
function _180c_export_isbn_row_type( $generator, array $headers = array() ): string {

	$row_type = is_object( $generator ) && isset( $generator->format_definition['row_type'] )
		? $generator->format_definition['row_type']
		: '';

	if ( in_array( $row_type, array( 'item', 'order' ), true ) ) {
		return $row_type;
	}

	foreach ( array_keys( $headers ) as $key ) {
		if ( is_string( $key ) && 0 === strpos( $key, 'item_' ) ) {
			return 'item';
		}
	}

	return 'order';
}


/**
 * Indique si des données de ligne transmises par le plugin sont en fait une
 * LISTE de lignes (mode « une ligne par article ») plutôt qu'une ligne.
 *
 * Même critère que `CSV_Export_Generator::write_data()`, qui décide ainsi de
 * l'écriture : le premier élément est-il lui-même un tableau ?
 *
 * @param array $order_data Données transmises au filtre `csv_order_row`.
 * @return bool
 */
function _180c_export_isbn_is_row_list( array $order_data ): bool {

	return is_array( reset( $order_data ) );
}


/**
 * Détermine si l'ISBN s'applique au format en cours d'export.
 *
 * Les deux formats par défaut et le format personnalisé la reçoivent. Tout
 * autre format (`import`, `legacy_single_column`, `legacy_one_row_per_item`)
 * est laissé intact.
 *
 * @param object $generator Instance du générateur d'export.
 * @return bool
 */
function _180c_export_isbn_format_applies( $generator ): bool {

	if ( ! is_object( $generator ) || ! isset( $generator->export_format ) ) {
		return false;
	}

	return in_array( $generator->export_format, array( 'default', 'default_one_row_per_item', 'custom' ), true );
}


/**
 * Insère des entrées dans un tableau associatif juste après une clé donnée.
 *
 * Si la clé de référence est absente, les entrées sont ajoutées en fin de
 * tableau : une colonne mal placée reste préférable à une colonne perdue.
 *
 * @param array  $source Tableau d'origine.
 * @param string $after  Clé de référence.
 * @param array  $insert Entrées à insérer.
 * @return array
 */
function _180c_export_isbn_insert_after( array $source, string $after, array $insert ): array {

	if ( ! array_key_exists( $after, $source ) ) {
		return array_merge( $source, $insert );
	}

	$position = array_search( $after, array_keys( $source ), true ) + 1;

	return array_merge(
		array_slice( $source, 0, $position, true ),
		$insert,
		array_slice( $source, $position, null, true )
	);
}


/**
 * Ajoute la colonne ISBN aux en-têtes CSV des exports de commandes.
 *
 * Un seul filtre couvre les trois formats : c'est le type de ligne qui décide
 * de la colonne à poser et de sa position. Une colonne déjà présente (ajoutée
 * par l'opérateur dans un mapping) n'est ni dupliquée ni déplacée.
 *
 * Mode article : après `item_sku`, à défaut après `item_name` (le format
 * personnalisé de production n'a pas de `item_sku`). Le format
 * `default_one_row_per_item` ayant `item_sku`, il est inchangé.
 *
 * @param array  $headers   En-têtes au format `clé => libellé`.
 * @param object $generator Instance du générateur d'export.
 * @return array
 */
function _180c_export_isbn_order_headers( $headers, $generator ) {

	if ( ! is_array( $headers ) || ! _180c_export_isbn_format_applies( $generator ) ) {
		return $headers;
	}

	if ( 'item' === _180c_export_isbn_row_type( $generator, $headers ) ) {

		if ( array_key_exists( _180C_EXPORT_ISBN_COLUMN_ITEM, $headers ) ) {
			return $headers;
		}

		return _180c_export_isbn_insert_after(
			$headers,
			array_key_exists( 'item_sku', $headers ) ? 'item_sku' : 'item_name',
			array( _180C_EXPORT_ISBN_COLUMN_ITEM => _180C_EXPORT_ISBN_COLUMN_ITEM )
		);
	}

	if ( array_key_exists( _180C_EXPORT_ISBN_COLUMN_ORDER, $headers ) ) {
		return $headers;
	}

	return _180c_export_isbn_insert_after(
		$headers,
		'line_items',
		array( _180C_EXPORT_ISBN_COLUMN_ORDER => _180C_EXPORT_ISBN_COLUMN_ORDER )
	);
}
add_filter( 'wc_customer_order_export_csv_order_headers', '_180c_export_isbn_order_headers', 10, 2 );


/**
 * Renseigne la colonne ISBN d'une ligne « une ligne par commande ».
 *
 * ⚠ Ce filtre est également appelé en mode « une ligne par article », où
 * `$order_data` est alors un TABLEAU DE LIGNES et non une ligne. D'où la garde
 * sur la FORME des données, sans laquelle on écraserait la structure entière.
 * La garde lit ce que le plugin transmet réellement, pas `row_type` : celui-ci
 * peut manquer dans la définition alors que le plugin sort une ligne par
 * article.
 *
 * `get_items()` sans argument ne rend que les lignes `line_item` : frais,
 * livraison et coupons sont donc ignorés sans avoir à les filtrer.
 *
 * @param array    $order_data Données de la ligne, au format `clé => valeur`.
 * @param WC_Order $order      Commande exportée.
 * @param object   $generator  Instance du générateur d'export.
 * @return array
 */
function _180c_export_isbn_order_row( $order_data, $order, $generator ) {

	if ( ! is_array( $order_data ) || ! $order instanceof WC_Order ) {
		return $order_data;
	}

	if ( _180c_export_isbn_is_row_list( $order_data ) ) {
		return $order_data;
	}

	if ( ! _180c_export_isbn_format_applies( $generator ) ) {
		return $order_data;
	}

	$isbns = array();

	foreach ( $order->get_items() as $item ) {

		if ( ! $item instanceof WC_Order_Item_Product ) {
			continue;
		}

		$isbn = _180c_get_item_isbn( $item );

		if ( '' !== $isbn ) {
			$isbns[] = $isbn;
		}
	}

	$order_data[ _180C_EXPORT_ISBN_COLUMN_ORDER ] = implode( _180C_EXPORT_ISBN_SEPARATOR, $isbns );

	return $order_data;
}
add_filter( 'wc_customer_order_export_csv_order_row', '_180c_export_isbn_order_row', 10, 3 );


/**
 * Renseigne la colonne ISBN d'une ligne « une ligne par article ».
 *
 * ⚠ Le `$item` transmis par le plugin est un TABLEAU (construit par
 * `CSV_Export_Generator::get_line_items()`), pas un objet de ligne. Sa clé `id`
 * porte l'identifiant de la ligne de commande, seul chemin vers l'objet
 * `WC_Order_Item_Product` dont le helper a besoin.
 *
 * Aucune garde sur `row_type` : le plugin n'appelle ce filtre qu'en mode
 * « une ligne par article ». Être appelé suffit à établir le type de ligne.
 *
 * @param array    $order_data Données de la ligne, au format `clé => valeur`.
 * @param array    $item       Données de la ligne article vues par le plugin.
 * @param WC_Order $order      Commande exportée.
 * @param object   $generator  Instance du générateur d'export.
 * @return array
 */
function _180c_export_isbn_item_row( $order_data, $item, $order, $generator ) {

	if ( ! is_array( $order_data ) || ! $order instanceof WC_Order ) {
		return $order_data;
	}

	if ( ! _180c_export_isbn_format_applies( $generator ) ) {
		return $order_data;
	}

	$order_data[ _180C_EXPORT_ISBN_COLUMN_ITEM ] = '';

	if ( ! is_array( $item ) || empty( $item['id'] ) ) {
		return $order_data;
	}

	$order_item = $order->get_item( $item['id'] );

	if ( $order_item instanceof WC_Order_Item_Product ) {
		$order_data[ _180C_EXPORT_ISBN_COLUMN_ITEM ] = _180c_get_item_isbn( $order_item );
	}

	return $order_data;
}
add_filter( 'wc_customer_order_export_csv_order_row_one_row_per_item', '_180c_export_isbn_item_row', 10, 4 );


/**
 * Expose les deux clés ISBN comme sources de données du builder de formats.
 *
 * Purement additif : aucun format enregistré n'est modifié. L'opérateur reste
 * libre d'ajouter — ou non — la colonne à un format personnalisé depuis
 * l'administration. `item_isbn` n'a de sens qu'avec un format dont la ligne
 * représente un article, `line_items_isbn` seulement avec une ligne par
 * commande ; le builder mélangeant déjà les deux familles dans le même select
 * (`item_sku` y côtoie `line_items`), les deux sont proposées ensemble et
 * placées auprès de leur voisine naturelle.
 *
 * @param array  $sources     Sources de données disponibles (liste plate).
 * @param string $export_type Type d'export : `orders`, `customers` ou `coupons`.
 * @return array
 */
function _180c_export_isbn_data_sources( $sources, $export_type ) {

	if ( ! is_array( $sources ) || 'orders' !== $export_type ) {
		return $sources;
	}

	foreach ( array(
		'item_sku'   => _180C_EXPORT_ISBN_COLUMN_ITEM,
		'line_items' => _180C_EXPORT_ISBN_COLUMN_ORDER,
	) as $after => $column ) {

		if ( in_array( $column, $sources, true ) ) {
			continue;
		}

		$position = array_search( $after, $sources, true );

		if ( false === $position ) {
			$sources[] = $column;
			continue;
		}

		array_splice( $sources, $position + 1, 0, array( $column ) );
	}

	return $sources;
}
add_filter( 'wc_customer_order_export_csv_format_data_sources', '_180c_export_isbn_data_sources', 10, 2 );
