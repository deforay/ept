---
title: Finalize Reports
summary: Build the reports again and lock them. Participants see only finalized reports
tags: [reports, finalize, distribution, publish, queue]
---

# Finaliser les rapports

Cette page est l'**étape 3** des trois étapes de rapport :

1. **Analyse → Évaluer les réponses** calcule les scores.
2. **Analyse → Générer les rapports** produit des rapports
   provisoires à vérifier.
3. **Analyse → Finaliser les rapports** *(cette page)* produit de
   nouveau les rapports et les verrouille.

> **Les participants ne voient que les rapports finalisés.** Tant
> que vous n'avez pas finalisé, chaque rapport généré est un rapport
> provisoire pour votre équipe. Après la finalisation, chaque
> participant peut télécharger son rapport depuis son tableau de
> bord.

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
| **Rapports provisoires** *(ambre)* | Les rapports provisoires | Rapports générés, non finalisés |
| **Rapports définitifs** *(vert)* | Les rapports finalisés, avec le fichier de tous les rapports des participants et le nombre de téléchargements | L'expédition est finalisée |
| **Résumé** *(vert)* | Le PDF du rapport de synthèse | L'expédition est finalisée |

## La colonne Actions

- **Finaliser** ouvre la page de finalisation. Sur cette page :
  1. Vérifiez le **Commentaire pour tous les participants de cette
     expédition**.
  2. Renseignez **Date d'approbation** et **Approuvé par**. Si vous
     laissez les deux vides, ePT enregistre votre nom et l'heure
     actuelle.
  3. Cliquez sur **Finaliser** pour mettre la tâche de rapports
     définitifs en file d'attente.
- **Créer un formulaire de feedback** apparaît quand l'expédition
  recueille un feedback et n'a pas encore de formulaire. Créez le
  formulaire, puis revenez finaliser.

Une expédition finalisée n'a aucun bouton dans la colonne Actions.

**Finaliser** est désactivé quand :

- **Les rapports ne sont pas générés.** Générez-les d'abord dans
  **Analyse → Générer les rapports**.
- **Le formulaire de feedback n'existe pas.** Cliquez sur **Créer
  un formulaire de feedback**.
- **Une tâche est en attente ou en cours.** Attendez qu'elle se
  termine, ou annulez-la. Survolez **Finaliser** pour voir la raison.

## Ce que fait la finalisation

1. Produit les rapports une dernière fois, avec les derniers scores,
   le dernier commentaire et le dernier fichier d'action corrective.
2. Marque l'expédition comme **finalisée** et enregistre l'heure.
3. **Affiche les rapports sur le tableau de bord de chaque
   participant.**
4. Verrouille l'expédition. Vous ne pouvez plus l'évaluer, générer
   ses rapports ou la finaliser de nouveau.

Vous pouvez encore modifier le commentaire avec **Mettre à jour le
commentaire**. Pour remplacer le PDF du rapport de synthèse, cliquez
sur **Remplacer le rapport de synthèse** sur l'expédition dans
**Analyse → Voir les expéditions finalisées**. Seuls les
administrateurs autorisés à remplacer les rapports de synthèse
finalisés le voient.

Vous ne pouvez pas annuler la finalisation. Vérifiez les rapports
provisoires avant de finaliser.

## La tâche de rapports définitifs tourne en arrière-plan

Après un clic sur **Finaliser**, la tâche tourne sur le serveur. Vous
n'avez pas besoin de rester sur la page.

Pendant la tâche, la colonne **État de l'expédition** affiche sa
progression, par exemple *Finalisation en cours · 37% (480/1 309)*.
Quand la tâche se termine, la ligne se met à jour et affiche
**Rapports définitifs** et **Résumé**.

Si la tâche échoue, la colonne d'état affiche un badge rouge
**Échec de la finalisation**. Survolez-le pour voir l'erreur.
L'expédition reste non finalisée, et les participants ne voient
rien. Corrigez la cause, puis finalisez de nouveau. **Configurer →
Suivi des tâches** affiche les détails.

## Quand une tâche est déjà en attente ou en cours

Une expédition exécute une seule tâche à la fois. Si vous finalisez
pendant une autre tâche, ePT ne lance pas une deuxième tâche :

- Si l'expédition est en cours d'évaluation, ePT refuse. Finalisez
  quand l'évaluation sera terminée.
- Si l'évaluation est seulement en attente, ePT propose de la
  retirer de la file d'attente et de finaliser à la place.
- Si une tâche de rapports est en attente ou en cours, ePT propose
  de l'arrêter, ou de la retirer de la file d'attente, et de
  finaliser à la place.

Cliquez sur **OK** pour remplacer la tâche. Cliquez sur **Annuler**
pour la garder.

## Annuler ou arrêter une tâche

Une expédition dont une tâche est en cours affiche un bouton sous
son état, dans la colonne **État de l'expédition** :

- **Annuler** retire de la file d'attente une tâche en attente.
- **Arrêter** arrête une tâche de rapports en cours. Une
  finalisation arrêtée laisse l'expédition non finalisée.

Le bouton affiche **Annuler** tant que la tâche attend dans la file.
Il devient **Arrêter** quand ePT démarre la tâche.

ePT vous demande de confirmer. L'expédition revient à l'étape où
elle était avant la tâche.

## Après la finalisation : prévenir les participants

La finalisation rend les rapports visibles. Elle n'envoie aucun
e-mail. Pour envoyer les rapports aux participants, utilisez
**Analyse → Voir les expéditions finalisées**.

## Conseils

- **Ne sautez pas la vérification.** Générez les rapports, vérifiez
  les rapports provisoires, puis finalisez.
- **Réévaluez avant de finaliser, pas après.** ePT bloque
  l'évaluation d'une expédition finalisée.
- **Le commentaire et le fichier d'action corrective sont intégrés
  aux PDF définitifs.** Vérifiez-les avant de cliquer sur
  **Finaliser**.
