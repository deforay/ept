---
title: Generate Reports
summary: Build draft per-participant and summary reports for internal review (not yet visible to participants)
tags: [reports, generate, distribution, draft, queue]
---

# Générer les rapports

Cette page est l'**étape 2** des trois étapes de rapport :

1. **Analyse → Évaluer les réponses** calcule les scores.
2. **Analyse → Générer les rapports** *(cette page)* produit des
   rapports provisoires à vérifier.
3. **Analyse → Finaliser les rapports** produit de nouveau les
   rapports et les verrouille. Les participants ne voient les
   rapports qu'après cette étape.

Les rapports produits ici sont **provisoires**. Vérifiez la mise en
page, les scores, les commentaires, les graphiques et les notes
d'action corrective avant de finaliser. **Les participants ne voient
pas les rapports provisoires.**

## Ouvrir une enquête PT

Le tableau du haut liste toutes les enquêtes PT.

1. Trouvez l'enquête.
2. Cliquez sur **Voir les expéditions** dans la colonne Action.

Le panneau **Expéditions dans le cadre de l'enquête PT** s'ouvre sous
la ligne, et le bouton devient **Masquer les expéditions**. Cliquez
dessus pour fermer le panneau. Ouvrir une autre enquête ferme celle
qui est ouverte.

Quand vous revenez sur cette page, ePT ouvre l'enquête que vous avez
ouverte la dernière fois. La première fois, il ouvre l'enquête la
plus récente. Si tous les panneaux sont fermés, le premier bouton
**Voir les expéditions** pulse pour que vous le trouviez.

Le panneau affiche les mêmes colonnes que **Évaluer l'enquête PT**.
Les deux dernières colonnes contiennent les boutons.

## La colonne Consulter et télécharger

| Bouton | Ce qu'il ouvre | Quand il apparaît |
|---|---|---|
| **Résultats** | La réponse et le score de chaque participant | Au moins un participant a répondu, et aucun rapport provisoire ou final n'existe encore. Ensuite, **Rapports provisoires** et **Rapports définitifs** affichent aussi les résultats |
| **Rapports provisoires** *(ambre)* | Les rapports provisoires. La page porte la mention DRAFT | Rapports générés, non finalisés |
| **Rapports définitifs** *(vert)* | Les rapports finalisés | L'expédition est finalisée |

## La colonne Actions

| Étape de l'expédition | Boutons |
|---|---|
| Évaluée, pas encore de rapports | **Générer les rapports** |
| Rapports générés | **Finaliser**, **Régénérer les rapports** |
| Finalisée | Aucun. Utilisez **Analyse → Finaliser les rapports** pour les téléchargements |

- **Générer les rapports** met une tâche de rapports en file
  d'attente pour l'expédition.
- **Régénérer les rapports** produit de nouveau les rapports
  provisoires avec la dernière évaluation, le dernier commentaire et
  le dernier fichier d'action corrective.
- **Finaliser** ouvre la page de finalisation. Vous y indiquez qui a
  approuvé les résultats, puis vous finalisez.

**Générer les rapports** est désactivé tant que l'expédition n'est
pas évaluée. Évaluez-la d'abord dans **Analyse → Évaluer les
réponses**.

## Les tâches de rapports tournent en arrière-plan

Après un clic sur **Générer les rapports** ou **Régénérer les
rapports**, la tâche tourne sur le serveur. Vous n'avez pas besoin
de rester sur la page. Vous pouvez la quitter et revenir plus tard.

Pendant la tâche, la colonne **État de l'expédition** affiche sa
progression, par exemple *En cours de génération · 37% (480/1 309)*.
La ligne se met à jour d'elle-même quand la tâche se termine.

Une enquête de plusieurs milliers de participants peut prendre
plusieurs minutes. Des expéditions différentes peuvent générer leurs
rapports en même temps.

Si la tâche échoue, la colonne d'état affiche un badge rouge
**Échec de la génération des rapports**. Survolez-le pour voir
l'erreur. Corrigez la cause, puis cliquez de nouveau sur **Générer
les rapports**. **Configurer → Suivi des tâches** affiche les
détails.

## Quand une tâche est déjà en attente ou en cours

Une expédition exécute une seule tâche à la fois. Pendant qu'une
tâche tourne, **Rapports provisoires** est masqué et **Finaliser**
est désactivé.

Si vous cliquez sur **Générer les rapports** ou **Régénérer les
rapports** pendant une tâche, ePT ne lance pas une deuxième tâche :

- Si l'expédition est en cours d'évaluation, ePT refuse. Générez les
  rapports quand l'évaluation sera terminée.
- Si l'évaluation est seulement en attente, ePT propose de la
  retirer de la file d'attente et de générer les rapports à la place.
- Si une tâche de rapports est en attente ou en cours, ePT propose
  de l'arrêter, ou de la retirer de la file d'attente, et de la
  relancer.

Cliquez sur **OK** pour remplacer la tâche. Cliquez sur **Annuler**
pour la garder.

## Annuler ou arrêter une tâche

Une expédition dont une tâche est en cours affiche un bouton sous
son état, dans la colonne **État de l'expédition** :

- **Annuler** retire de la file d'attente une tâche en attente.
- **Arrêter** arrête une tâche de rapports en cours. Vous pourrez
  générer les rapports de nouveau plus tard.

Le bouton affiche **Annuler** tant que la tâche attend dans la file.
Il devient **Arrêter** quand ePT démarre la tâche.

ePT vous demande de confirmer. L'expédition revient à l'étape où
elle était avant la tâche.

Vous ne pouvez pas arrêter une évaluation déjà commencée. Attendez
qu'elle se termine.

## Ce qui est produit

Chaque tâche produit :

- **Les rapports par participant** : un PDF par participant, avec le
  résultat, les scores, les commentaires et la note d'action
  corrective.
- **Le rapport de synthèse** : un PDF pour l'expédition, avec les
  statistiques globales, les graphiques et la répartition des
  réussites et des échecs.

Les participants peuvent télécharger leur rapport depuis leur
tableau de bord après la finalisation.

## Conseils

- **Générez, vérifiez, puis finalisez.** Vous ne pouvez pas annuler
  la finalisation.
- **Régénérez après chaque modification.** Modifier un commentaire,
  remplacer un fichier d'action corrective ou réévaluer ne
  reconstruit pas les PDF. Cliquez sur **Régénérer les rapports**
  pour obtenir de nouveaux rapports provisoires.
