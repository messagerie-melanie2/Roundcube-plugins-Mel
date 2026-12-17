<?php
/**
 * Libellés du plugin bnum_pj — langue de référence : fr_FR.
 */

$labels = [];

// --- Envoi ------------------------------------------------------------------
$labels['nc_used'] = 'Les pièces jointes ont été converties en liens de stockage (lecture seule, valables jusqu\'au $date).';
$labels['nc_links_intro'] = 'Pièces jointes (liens de stockage en lecture seule, valables jusqu\'au $date) :';
$labels['nc_fallback'] = 'Le stockage n\'a pas pu être utilisé : le service France Transfert prend le relais.';
$labels['nc_failed_no_fallback'] = 'Le stockage n\'a pas pu être utilisé et aucun autre service n\'est disponible : le message est envoyé avec ses pièces jointes.';
$labels['test_failed'] = 'La gestion des pièces jointes volumineuses a échoué : le message est envoyé avec ses pièces jointes.';
$labels['oversize_title'] = 'Inclure dans le stockage';
$labels['oversize_help'] = 'Les pièces jointes dépassent la limite fixée : elles seront téléversées dans le stockage et ajoutées au message sous forme de lien.';
$labels['links_not_inserted'] = 'Les pièces jointes ont été déposées dans le stockage mais leurs liens n\'ont pas pu être ajoutés au message : il n\'a pas été envoyé. Copiez les liens ci-dessous dans votre message avant de l\'envoyer.';
$labels['links_not_inserted_title'] = 'Liens des pièces jointes';
$labels['links_close'] = 'Fermer';
$labels['unmanaged'] = 'Les pièces jointes dépassent le seuil mais aucun service de liens n\'est disponible : le message est envoyé avec ses pièces jointes.';

// --- Lecture : sauvegarde dans stockage et détachement ---------------------
$labels['detach_button'] = 'Enregistrer les pièces jointes dans le stockage';
$labels['detach_menu'] = 'Détacher et sauvegarder dans stockage';
$labels['detach_confirm'] = 'Les pièces jointes seront enregistrées dans le stockage puis remplacées par des liens dans un nouveau message. L\'original sera déplacé dans la corbeille. Continuer ?';
$labels['detach_success'] = 'Pièces jointes enregistrées dans le stockage (dossier « $folder ») et retirées du message.';
$labels['detach_error'] = 'Impossible d\'enregistrer les pièces jointes dans le stockage : le message n\'a pas été modifié.';
$labels['detached_intro'] = 'Pièces jointes déplacées dans le stockage :';
$labels['detach_reason_no_attachments'] = 'Ce message ne contient aucune pièce jointe à enregistrer.';
$labels['detach_reason_secured'] = 'Ce message est signé ou chiffré : ses pièces jointes ne peuvent pas être détachées.';
$labels['detach_reason_excluded_folder'] = 'Les pièces jointes des boîtes partagées, de la corbeille et des indésirables ne peuvent pas être détachées.';
$labels['detach_reason_multiple_bodies'] = 'Ce message contient plusieurs parties de texte (pied de liste de diffusion, texte après une image…) : le détacher ferait perdre une partie de son contenu.';
$labels['detach_reason_calendar'] = 'Ce message contient une invitation : le détacher empêcherait de l\'accepter.';
$labels['detach_reason_quota'] = 'Votre espace de stockage est insuffisant pour enregistrer ces pièces jointes.';
