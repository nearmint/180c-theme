/**
 * Checkout 180°C — interactions.
 *
 * Vanilla pur, AUCUNE dépendance jQuery, strictement isolé du JS WooCommerce :
 * on ne redéfinit aucun event WC, on n'intercepte pas l'update AJAX
 * (`update_checkout`) ni le rendu du paiement. Si `window.jQuery` existe, on ne
 * l'utilise pas.
 *
 * Périmètre :
 *  1. Accordéon coupon (notre déclencheur ; WC masque le formulaire à l'init).
 *  2. Verrou du récap déplié sur desktop (le <details> reste ouvert ≥ 1024px).
 *  3. États du bouton de paiement (disabled + aria-busy + label) au submit,
 *     reset sur apparition d'une .woocommerce-error (dans ou hors du form).
 *  4. Montant dynamique dans le label du bouton (« Payer 39,00 € »), réactualisé
 *     après chaque update AJAX du récap.
 *  5. Rechargement au retour arrière depuis PayPal (page figée par le bfcache).
 *
 * Validation : entièrement déléguée à WooCommerce (validation serveur + son
 * affichage natif). Le thème n'ajoute AUCUNE validation côté client, pour ne
 * pas dupliquer les messages d'erreur (« Ce champ est requis. » + « … est
 * obligatoire. »).
 */

const LG_QUERY = '(min-width: 1024px)';
const BASE_LABEL = 'Payer';
const BUSY_LABEL = 'Paiement en cours…';

let idleLabel = BASE_LABEL;

// add_payment_info (L4) : une seule émission par session de checkout.
let paymentInfoSent = false;

/* ------------------------------------------------------------------ *
 * 1. Accordéon coupon
 * ------------------------------------------------------------------ */

function initCoupon() {
  const trigger = document.querySelector( '.checkout__coupon-trigger' );
  const panel = document.querySelector( 'form.checkout_coupon' );
  if ( ! trigger || ! panel ) {
    return;
  }

  const setOpen = ( open ) => {
    trigger.setAttribute( 'aria-expanded', String( open ) );
    panel.style.display = open ? '' : 'none';
    if ( open ) {
      const input = panel.querySelector( '#coupon_code' );
      if ( input ) {
        input.focus();
      }
    }
  };

  // WC masque le formulaire à l'init ; on aligne notre état (replié).
  setOpen( false );

  // Un <button> déclenche déjà click sur Enter/Espace : un seul handler suffit.
  trigger.addEventListener( 'click', () => {
    setOpen( trigger.getAttribute( 'aria-expanded' ) !== 'true' );
  } );

  // WC pose son message d'erreur DANS le parent du champ
  // (`p.checkout__coupon-field`, après le bouton), mais ne le retire qu'en
  // cherchant `#coupon_code.next( '.coupon-error-notice' )`, c'est-à-dire le
  // frère immédiat de l'input, qui est ici le bouton. Avec notre markup, les
  // messages s'empileraient à chaque tentative refusée. On les retire nous-mêmes
  // à la soumission, sans toucher à l'application AJAX native : WC traite le
  // même `submit` et répond de façon asynchrone, donc après ce nettoyage.
  panel.addEventListener( 'submit', () => {
    panel.querySelectorAll( '.coupon-error-notice' ).forEach( ( el ) => el.remove() );
  } );

  // WC replie lui-même le panneau (`slideUp`) après un coupon appliqué ou
  // retiré, mais ne met à jour que son déclencheur natif `a.showcoupon`, absent
  // ici. On recale `aria-expanded` sur l'état réel du panneau à chaque
  // changement de style, sinon le bouton resterait « ouvert » et il faudrait
  // deux clics pour rouvrir.
  new MutationObserver( () => {
    const open = window.getComputedStyle( panel ).display !== 'none';
    if ( trigger.getAttribute( 'aria-expanded' ) !== String( open ) ) {
      trigger.setAttribute( 'aria-expanded', String( open ) );
    }
  } ).observe( panel, { attributes: true, attributeFilter: [ 'style' ] } );
}

/* ------------------------------------------------------------------ *
 * 2. Verrou du récap déplié sur desktop
 * ------------------------------------------------------------------ */

function initSummaryLock() {
  const details = document.querySelector( '.checkout__summary' );
  if ( ! details || details.tagName !== 'DETAILS' ) {
    return;
  }
  const summary = details.querySelector( '.checkout__summary-toggle' );
  const mq = window.matchMedia( LG_QUERY );
  const isDesktop = () => mq.matches;

  // Empêche le repli au clic sur desktop.
  if ( summary ) {
    summary.addEventListener( 'click', ( event ) => {
      if ( isDesktop() ) {
        event.preventDefault();
      }
    } );
  }

  // Ré-assertion sur l'event toggle (sécurité clavier / autres déclencheurs).
  details.addEventListener( 'toggle', () => {
    if ( isDesktop() && ! details.open ) {
      details.open = true;
    }
  } );

  const apply = () => {
    if ( isDesktop() ) {
      details.open = true;
    }
  };
  apply();

  if ( mq.addEventListener ) {
    mq.addEventListener( 'change', apply );
  } else {
    window.addEventListener( 'resize', apply );
  }
}

/* ------------------------------------------------------------------ *
 * 3 & 4. États du bouton + montant dynamique
 * ------------------------------------------------------------------ */

function getPlaceOrder() {
  return document.getElementById( 'place_order' );
}

function setButtonLabel( btn, text ) {
  // Évite toute mutation inutile (sinon boucle avec le MutationObserver récap).
  if ( btn.textContent !== text ) {
    btn.textContent = text;
  }
}

function readTotal() {
  const el = document.querySelector( '.order-total .amount' );
  return el ? el.textContent.trim() : '';
}

function refreshIdleLabel() {
  const btn = getPlaceOrder();
  if ( ! btn ) {
    return;
  }
  const total = readTotal();
  idleLabel = total ? `${ BASE_LABEL } ${ total }` : BASE_LABEL;
  if ( btn.getAttribute( 'aria-busy' ) !== 'true' ) {
    setButtonLabel( btn, idleLabel );
  }
}

function setBusy( btn ) {
  btn.disabled = true;
  btn.setAttribute( 'aria-busy', 'true' );
  setButtonLabel( btn, BUSY_LABEL );
}

function clearBusy( btn ) {
  btn.disabled = false;
  btn.removeAttribute( 'aria-busy' );
  setButtonLabel( btn, idleLabel );
}

function initButton( form ) {
  refreshIdleLabel();

  // Réactualise le montant après chaque update AJAX du récap (sans jQuery).
  const review = document.getElementById( 'order_review' );
  if ( review ) {
    const amountObserver = new MutationObserver( () => refreshIdleLabel() );
    amountObserver.observe( review, { childList: true, subtree: true } );
  }

  // Une erreur est-elle apparue depuis le dernier submit ? Remis à zéro en
  // capture sur `document`, donc avant tout handler du form (WC, Stripe).
  let hasFailed = false;
  document.addEventListener( 'submit', ( event ) => {
    if ( event.target === form ) {
      hasFailed = false;
    }
  }, true );

  // États au submit (bubbling). On défère pour laisser WC sérialiser le form.
  // La validation est entièrement déléguée à WooCommerce et à Stripe. Stripe
  // peut refuser de façon SYNCHRONE (CGV non cochées, champ vide) : l'erreur
  // est alors déjà affichée quand le délai expire, et rien ne viendrait plus
  // libérer le bouton. Dans ce cas, on ne le passe pas en état occupé.
  form.addEventListener( 'submit', () => {
    // L4 : l'info de paiement est saisie (Stripe Payment Element hosté) et
    // l'utilisateur valide → proxy fiable pour add_payment_info. Le thème reste
    // isolé du JS Stripe : on n'accède pas à l'instance Elements (cf. en-tête).
    trackAddPaymentInfo();
    window.setTimeout( () => {
      const btn = getPlaceOrder();
      if ( btn && ! hasFailed ) {
        setBusy( btn );
      }
    }, 0 );
  } );

  // Reset du bouton dès qu'une .woocommerce-error est AJOUTÉE dans la page (on
  // n'écoute aucun event jQuery WC). On observe toute la page checkout et pas
  // seulement le form : Stripe écrit ses erreurs dans le premier
  // `.woocommerce-notices-wrapper`, placé au-dessus du form.
  const isError = ( node ) =>
    node instanceof Element &&
    ( node.matches( '.woocommerce-error' ) || node.querySelector( '.woocommerce-error' ) );

  const errorObserver = new MutationObserver( ( mutations ) => {
    if ( ! mutations.some( ( m ) => [ ...m.addedNodes ].some( isError ) ) ) {
      return;
    }
    hasFailed = true;
    const btn = getPlaceOrder();
    if ( btn && btn.getAttribute( 'aria-busy' ) === 'true' ) {
      clearBusy( btn );
    }
  } );
  errorObserver.observe( form.closest( '.checkout-page' ) || document.body, {
    childList: true,
    subtree: true,
  } );
}

/* ------------------------------------------------------------------ *
 * 5. Accordéon paiement — affordance ARIA (chevron)
 *
 * Reflète l'état de l'accordéon (aria-expanded sur l'en-tête → chevron pivoté
 * en CSS) sur le radio natif sélectionné. On NE gère PAS le show/hide du
 * `.payment_box` : c'est le JS de WooCommerce (slideUp/slideDown) qui le pilote.
 * On se contente d'écouter passivement le `change` du radio (aucun
 * preventDefault, aucun event jQuery WC, aucune interception de l'update AJAX).
 *
 * Délégation sur `document` : le bloc `#payment` est remplacé à chaque
 * `update_checkout` (fragment AJAX) — un listener délégué survit au remplacement,
 * et le markup re-rendu porte déjà le bon aria-expanded côté serveur (chosen).
 * ------------------------------------------------------------------ */

function syncPaymentAccordion() {
  const radios = document.querySelectorAll(
    '#payment input[name="payment_method"]'
  );
  radios.forEach( ( radio ) => {
    const header = document.querySelector(
      `label.checkout-payment__header[for="${ radio.id }"]`
    );
    // aria-expanded n'existe que sur les en-têtes avec panneau (aria-controls).
    if ( header && header.hasAttribute( 'aria-controls' ) ) {
      header.setAttribute( 'aria-expanded', radio.checked ? 'true' : 'false' );
    }
  } );
}

function initPaymentAccordion() {
  document.addEventListener( 'change', ( event ) => {
    const target = event.target;
    if (
      target instanceof HTMLInputElement &&
      target.name === 'payment_method'
    ) {
      syncPaymentAccordion();
    }
  } );

  // Synchronise l'état initial (et reste sans effet si le bloc paiement est absent).
  syncPaymentAccordion();
}

/* ------------------------------------------------------------------ *
 * 5 bis. Retour arrière depuis PayPal
 *
 * PayPal quitte le site par une redirection. Si le client revient avec le bouton
 * « précédent », le navigateur peut restaurer la page telle qu'il l'a quittée
 * (bfcache) : bouton désactivé, form voilé et marqué `.processing` par WC. Plus
 * aucun paiement n'est alors possible, même par carte. Le voile et l'état WC ne
 * nous appartiennent pas : on recharge, ce qui renouvelle aussi le nonce.
 * ------------------------------------------------------------------ */

function initBackForwardReset() {
  window.addEventListener( 'pageshow', ( event ) => {
    if ( event.persisted ) {
      window.location.reload();
    }
  } );
}

/* ------------------------------------------------------------------ *
 * 6. Placeholder du champ de recherche select2 (sélecteur Pays)
 * ------------------------------------------------------------------ */

const COUNTRY_SEARCH_PLACEHOLDER = 'Rechercher un pays';

function initCountrySearchPlaceholder() {
  // select2 (WooCommerce) injecte le champ de recherche en fin de <body> à
  // l'ouverture du dropdown et lui donne le focus : le champ n'existe pas avant.
  // Délégation focusin (aucune dépendance jQuery, aucun MutationObserver
  // permanent). On ne cible que le dropdown du sélecteur Pays — l'id de la liste
  // de résultats vaut `select2-billing_country-results` / `…shipping_country…` —
  // afin de ne PAS poser ce libellé sur le select2 d'un éventuel champ « État ».
  document.addEventListener( 'focusin', ( event ) => {
    const field = event.target;
    if (
      ! ( field instanceof HTMLInputElement ) ||
      ! field.classList.contains( 'select2-search__field' ) ||
      field.placeholder
    ) {
      return;
    }

    const dropdown = field.closest( '.select2-dropdown' );
    const results = dropdown && dropdown.querySelector( '.select2-results__options' );
    if ( results && /country/i.test( results.id ) ) {
      field.placeholder = COUNTRY_SEARCH_PLACEHOLDER;
    }
  } );
}

/* ------------------------------------------------------------------ *
 * add_payment_info (L4) — tracking GA4
 *
 * Les champs Stripe (Payment Element) sont hostés dans une iframe : le thème,
 * volontairement isolé du JS WooCommerce/Stripe, n'a pas accès à l'instance
 * Elements pour écouter son event `change`. On émet donc add_payment_info au
 * moment où l'utilisateur valide la commande (proxy fiable, non fragile), une
 * seule fois par session. cf TRACKING_PLAN.md §4.1.
 * ------------------------------------------------------------------ */

function readTotalAmount() {
  const num = parseFloat( readTotal().replace( /[^\d,.-]/g, '' ).replace( ',', '.' ) );
  return Number.isFinite( num ) ? num : undefined;
}

function selectedPaymentType() {
  const checked = document.querySelector(
    '#payment input[name="payment_method"]:checked'
  );
  const id = checked ? checked.value : '';
  // Stripe = gateway encaissante (cf audit Phase 0) → "card" ; sinon l'id brut.
  if ( id === 'stripe' || id.indexOf( 'stripe' ) === 0 ) {
    return 'card';
  }
  return id || undefined;
}

function trackAddPaymentInfo() {
  if ( paymentInfoSent ) {
    return;
  }
  paymentInfoSent = true;

  const params = { currency: 'EUR' };
  const value = readTotalAmount();
  if ( value !== undefined ) {
    params.value = value;
  }
  const paymentType = selectedPaymentType();
  if ( paymentType ) {
    params.payment_type = paymentType;
  }
  window._180c?.ga4?.event?.( 'add_payment_info', params );
}

/* ------------------------------------------------------------------ *
 * Init
 * ------------------------------------------------------------------ */

export function init() {
  const form = document.querySelector( 'form.checkout' );
  if ( ! form ) {
    return;
  }

  initCoupon();
  initSummaryLock();
  initButton( form );
  initPaymentAccordion();
  initBackForwardReset();
  initCountrySearchPlaceholder();
}
