/**
 * Replie la liste des pièces jointes au-delà de N éléments (`data-visible` du bouton) et
 * active le bouton « Afficher les autres pièces jointes ».
 *
 * Sans ce script, le bouton reste masqué (attribut `hidden`) et toutes les pièces jointes sont visibles.
 * Les libellés viennent du bouton (`data-label-more` / `data-label-less`, rendus par le PHP).
 * Déplié, le bouton n'affiche plus que son icône (chevron haut) : son nom accessible reste fourni
 * par `aria-label`.
 */
const SELECTOR_BUTTON = '.bnum-attachments__more';

/**
 * Affiche ou masque les pièces jointes au-delà de la limite et met à jour le bouton.
 *
 * @param {HTMLButtonElement} button - Bouton déplier/replier
 * @param {boolean} expanded - `true` : toutes les pièces jointes sont visibles
 * @returns {void}
 */
function apply_state(button, expanded) {
  const visible = Number(button.dataset.visible);
  const list = document.getElementById(button.getAttribute('aria-controls'));

  [...list.children].forEach((item, i) => {
    item.hidden = !expanded && i >= visible;
  });

  button.setAttribute('aria-expanded', String(expanded));
  // Les attributs data-icon / data-icon-margin ne sont lus qu'à la construction du bouton du
  // design system : après coup, il faut passer par ses propriétés. Sans texte (déplié), la marge
  // de l'icône est supprimée pour que la pastille reste compacte.
  button.icon = expanded ? 'keyboard_arrow_up' : 'keyboard_arrow_down';
  button.iconMargin = expanded ? '0px' : null;
  button.setAttribute(
    'aria-label',
    expanded ? button.dataset.ariaLess : button.dataset.ariaMore,
  );
  button.textContent = expanded
    ? button.dataset.labelLess
    : button.dataset.labelMore;
}

/**
 * Initialise le bouton s'il existe.
 *
 * @returns {Promise<void>}
 */
async function init() {
  const button = document.querySelector(SELECTOR_BUTTON);

  if (!button) return;

  // Les propriétés `icon` / `iconMargin` n'existent qu'une fois le bouton du design system défini
  await customElements.whenDefined(button.localName);

  button.hidden = false;
  button.addEventListener('click', () =>
    apply_state(button, button.getAttribute('aria-expanded') !== 'true'),
  );
  apply_state(button, false);
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', init);
} else {
  init();
}
