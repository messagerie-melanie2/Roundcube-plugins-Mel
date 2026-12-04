/**
 * Relie les items du menu « Actions » du bloc des pièces jointes aux commandes rcmail.
 *
 * Écoute l'événement `bnum-menu-select` émis par `bnum-menu-button` (voir mel_elastic) :
 * un item porte soit une commande (`data-command`), soit une adresse à ouvrir (`data-href`,
 * ex. téléchargement du zip des pièces jointes).
 */
document.addEventListener('bnum-menu-select', (e) => {
  if (!e.target.closest('.bnum-attachments')) return;

  const { command, item } = e.detail;
  const href = item.getAttribute('data-href');

  if (command) rcmail.command(command);
  else if (href) window.location.assign(href);
});
