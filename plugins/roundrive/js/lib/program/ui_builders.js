import {
  HTMLBnumAlertError,
  HTMLBnumAlertSuccess,
  HTMLBnumButton,
  HTMLBnumButtonGroup,
  HTMLBnumIcon,
} from '../../../../../skins/mel_elastic/design-system/ds-module-bnum.js';

/**
 * Fabriques de petits éléments du design system, communes aux modales de stockage.
 */

/** Variantes de bouton disponibles (valeurs de `data-variation`). */
export const ButtonVariation = Object.freeze({
  PRIMARY: 'primary',
  SECONDARY: 'secondary',
  TERTIARY: 'tertiary',
  LINK: 'tertiary-no-outline',
});

/** Types d'alerte disponibles. */
export const AlertType = Object.freeze({
  SUCCESS: HTMLBnumAlertSuccess,
  ERROR: HTMLBnumAlertError,
});

/**
 * Crée une icône décorative (masquée aux technologies d'assistance).
 *
 * @param {string} name - Nom de l'icône Material Symbols
 * @returns {HTMLBnumIcon} Icône
 */
export function create_icon(name) {
  const icon = document.createElement(HTMLBnumIcon.TAG);
  icon.textContent = name;
  icon.setAttribute('aria-hidden', 'true');

  return icon;
}

/**
 * Crée un bouton du design system.
 *
 * @param {string} label - Libellé du bouton
 * @param {Object} [options] - Options
 * @param {string} [options.variation=ButtonVariation.PRIMARY] - Variante ({@link ButtonVariation})
 * @param {string} [options.icon] - Icône Material Symbols
 * @param {boolean} [options.disabled=false] - Bouton désactivé
 * @returns {HTMLElement} Bouton
 */
export function create_button(
  label,
  { variation = ButtonVariation.PRIMARY, icon = null, disabled = false } = {},
) {
  const button = document.createElement(HTMLBnumButton.TAG);
  button.textContent = label;
  button.setAttribute('type', 'button');
  button.setAttribute('data-variation', variation);

  if (icon) {
    button.setAttribute('data-icon', icon);
    button.setAttribute('data-icon-pos', 'left');
  }
  if (disabled) button.setAttribute('disabled', '');

  return button;
}

/**
 * Regroupe des boutons dans un groupe qui passe à la ligne automatiquement.
 *
 * @param {Array<HTMLElement>} buttons - Boutons
 * @param {'left'|'right'|'between'} [align='right'] - Alignement
 * @returns {HTMLBnumButtonGroup} Groupe de boutons
 */
export function create_button_group(buttons, align = 'right') {
  const group = document.createElement(HTMLBnumButtonGroup.TAG);
  group.setAttribute('data-align', align);
  group.append(...buttons);

  return group;
}

/**
 * Crée une alerte courte.
 *
 * @param {Function} type - Classe de l'alerte ({@link AlertType})
 * @param {string|Array<Node|string>} message - Message (texte ou nœuds, jamais du HTML)
 * @returns {HTMLElement} Alerte
 */
export function create_alert(type, message) {
  const alert = document.createElement(type.TAG);
  alert.setAttribute('data-size', 'sm');
  alert.append(...[message].flat());

  return alert;
}

/**
 * Crée un titre de modale : une icône décorative suivie du texte.
 * L'élément est focusable par programme pour y placer le focus lors d'un changement d'écran.
 *
 * @param {string} icon - Icône Material Symbols
 * @param {string} text - Texte du titre
 * @returns {HTMLSpanElement} Élément à placer dans le slot `title`
 */
export function create_title(icon, text) {
  const title = document.createElement('span');
  title.slot = 'title';
  title.className = 'roundrive-title';
  title.tabIndex = -1;
  title.append(create_icon(icon), text);

  return title;
}

/**
 * Élément qui a le focus, en traversant les shadow DOM.
 *
 * @returns {?HTMLElement} Élément actif
 */
export function get_deep_active_element() {
  let active = document.activeElement;

  while (active?.shadowRoot?.activeElement) active = active.shadowRoot.activeElement;

  return active instanceof HTMLElement ? active : null;
}
