---
title: Evaluate PT Survey
summary: Score participant responses, then generate and finalize reports
tags: [evaluate, evaluation, reports, finalize, re-evaluate]
---

# Évaluer l'enquête PT

Venez ici pour **évaluer** les réponses des participants.
L'évaluation applique les règles de notation et calcule le score et
la réussite ou l'échec de chaque participant.

Vous pouvez évaluer une expédition autant de fois que nécessaire.
Chaque évaluation utilise les réponses et les règles les plus
récentes. **Les participants ne voient rien tant que vous n'avez pas
généré et finalisé les rapports.**

## Étape 1 : ouvrir une enquête PT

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

## Étape 2 : lire le panneau des expéditions

Le panneau liste toutes les expéditions de l'enquête.

| Colonne | Contenu |
|---|---|
| Code de l'expédition, Programme | L'expédition |
| Nombre d'échantillons | Les échantillons du panel |
| Nombre de participants | Les laboratoires de l'expédition |
| Nombre de réponses | Les laboratoires qui ont répondu |
| Réponse% | Le taux de réponse |
| Nombre de réussites | Les réussites de la dernière évaluation. Zéro tant que vous n'avez pas évalué |
| État de l'expédition | L'étape de l'expédition. Voir **État de l'expédition** ci-dessous |
| Consulter et télécharger | Ce que vous pouvez consulter : résultats et rapports |
| Actions | Ce que vous pouvez faire ensuite |

## La colonne Consulter et télécharger

| Bouton | Ce qu'il ouvre | Quand il apparaît |
|---|---|---|
| **Résultats** | La réponse et le score de chaque participant. Voir **Afficher / Réévaluer l'expédition** | Au moins un participant a répondu |
| **Rapports provisoires** *(ambre)* | Les rapports provisoires, à vérifier. Les participants ne les voient pas | Rapports générés, non finalisés |
| **Rapports définitifs** *(vert)* | Les rapports finalisés | L'expédition est finalisée |

## La colonne Actions

Le bouton plein est l'étape suivante. Les boutons à contour qui le
suivent refont une étape précédente ou servent à une action annexe.

Les étapes suivent toujours cet ordre :

> **Évaluer** → **Générer les rapports** → **Finaliser**

| Étape de l'expédition | Étape suivante | Autres boutons |
|---|---|---|
| Réponses reçues, non évaluée | **Évaluer** | **Relancer** |
| Évaluée | **Générer les rapports** | **Réévaluer**, **Plage VL**, **Relancer** |
| Rapports générés | **Finaliser** | **Réévaluer**, **Régénérer les rapports**, **Plage VL**, **Relancer** |
| Finalisée | Aucune | Aucun |

- **Évaluer** et **Réévaluer** mettent une tâche d'évaluation en
  file d'attente. La ligne affiche **En attente d’évaluation**, puis
  **Évaluation en cours**.
- **Générer les rapports** et **Régénérer les rapports** mettent une
  tâche de rapports en file d'attente. Les rapports sont
  provisoires.
- **Finaliser** ouvre la page de finalisation. Vous y indiquez qui a
  approuvé les résultats, puis vous finalisez.
- **Plage VL** n'apparaît que pour les expéditions VL. Il ouvre
  l'éditeur des plages de référence manuelles. Définissez les plages
  avant de générer les rapports, car elles changent la réussite ou
  l'échec.
- **Relancer** envoie un e-mail aux laboratoires qui n'ont pas
  répondu. Le libellé indique leur nombre. Il n'apparaît que tant
  que les réponses sont ouvertes : avant la date limite, et avant que
  l'expédition soit finalisée ou annulée. Chaque clic envoie un
  e-mail à chaque laboratoire.
- **Créer un formulaire de feedback** remplace **Finaliser** quand
  l'expédition recueille un feedback et n'a pas encore de formulaire.
  Créez d'abord le formulaire. **Finaliser** reste désactivé tant
  qu'il n'existe pas.

Si aucun participant n'a répondu, la colonne Actions est vide.

**Une fois l'expédition finalisée, vous ne pouvez plus l'évaluer.**
La finalisation verrouille l'expédition et montre les rapports aux
participants. Vérifiez les rapports provisoires avant de finaliser.

## État de l'expédition

La colonne État de l'expédition indique l'étape : *Expédiée*,
*Évalué*, *Rapports générés* ou *Finalisé*.

Pendant qu'une tâche tourne pour l'expédition, la colonne nomme la
tâche :

| État | Signification |
|---|---|
| **En attente d’évaluation** | L'évaluation attend de démarrer |
| **Évaluation en cours** | L'évaluation tourne |
| **En file d'attente**, **En cours de génération**, **Finalisation en cours** | Une tâche de rapports attend ou tourne. Une tâche en cours affiche sa progression, par exemple *En cours de génération · 37% (480/1 309)* |

La ligne se met à jour d'elle-même quand la tâche se termine.

Deux badges peuvent apparaître sous l'état :

- **Nécessite une réévaluation** signifie que de nouvelles réponses
  sont arrivées après la dernière évaluation. Cliquez sur
  **Réévaluer**.
- **Échec de l’évaluation**, **Échec de la génération des rapports**
  ou **Échec de la finalisation** *(rouge)* signifie que la dernière
  tâche s'est arrêtée sur une erreur. Survolez le badge pour voir
  l'erreur. Relancez la tâche. **Configurer → Suivi des tâches**
  affiche les détails. Le badge disparaît après la prochaine
  évaluation réussie.

## Quand une tâche est déjà en attente ou en cours

Une expédition exécute une seule tâche à la fois. Des expéditions
différentes peuvent tourner en même temps.

Pendant qu'une tâche tourne, **Résultats** et **Rapports
provisoires** sont masqués et **Finaliser** est désactivé. Si vous
cliquez sur **Évaluer**, **Générer les rapports** ou **Régénérer les
rapports**, ePT ne lance pas une deuxième tâche. Il indique quelle
tâche est en cours et peut proposer de la remplacer :

| En cours | Vous cliquez sur | Ce que fait ePT |
|---|---|---|
| Évaluation en attente | Réévaluer | Rien. L'évaluation est déjà en file d'attente |
| Évaluation en attente | Générer les rapports | Propose de retirer l'évaluation de la file d'attente et de générer les rapports à la place |
| Évaluation en cours | Réévaluer | Propose de réévaluer quand cette évaluation sera terminée |
| Évaluation en cours | Générer les rapports | Refuse. Générez les rapports quand l'évaluation sera terminée |
| Tâche de rapports en attente ou en cours | Réévaluer ou Générer les rapports | Propose d'arrêter la tâche de rapports, ou de la retirer de la file d'attente, et de lancer la vôtre à la place |

Cliquez sur **OK** pour remplacer la tâche. Cliquez sur **Annuler**
pour la garder.

## Annuler ou arrêter une tâche

Une expédition dont une tâche est en cours affiche un bouton sous
son état, dans la colonne **État de l'expédition** :

- **Annuler** retire de la file d'attente une tâche en attente.
- **Arrêter** arrête une tâche de rapports en cours.

Le bouton affiche **Annuler** tant que la tâche attend dans la file.
Il devient **Arrêter** quand ePT démarre la tâche.

ePT vous demande de confirmer. L'expédition revient à l'étape où
elle était avant la tâche.

Vous ne pouvez pas arrêter une évaluation déjà commencée, car les
scores resteraient à moitié mis à jour. Attendez qu'elle se termine.

## Conseils

- **Évaluez aussi souvent que nécessaire.** Chaque évaluation
  remplace les scores précédents. Les participants ne voient que ce
  que vous finalisez.
- **Générez les rapports avant de finaliser** pour vérifier les PDF.
  Vous ne pouvez pas annuler la finalisation.
- **Si une tâche a échoué, relancez-la depuis cette page.** Vous
  n'avez rien à corriger dans la base de données.
