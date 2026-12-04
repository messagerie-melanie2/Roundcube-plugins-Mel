/**
 * Replie la liste des pièces jointes au-delà de N éléments (`data-visible` du bouton) et
 * active le bouton « Afficher les autres pièces jointes ».
 *
 * Sans ce script, le bouton reste masqué (attribut `hidden`) et toutes les pièces jointes sont visibles.
 * Les libellés viennent du bouton (`data-label-more` / `data-label-less`, rendus par le PHP).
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
  button.setAttribute('data-icon', expanded ? 'keyboard_arrow_up' : 'keyboard_arrow_down');
  button.textContent = expanded
    ? button.dataset.labelLess
    : button.dataset.labelMore;
}

/**
 * Initialise le bouton s'il existe.
 *
 * @returns {void}
 */
function init() {
  const button = document.querySelector(SELECTOR_BUTTON);

  if (!button) return;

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
