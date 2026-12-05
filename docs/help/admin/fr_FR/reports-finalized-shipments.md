---
title: View Finalized Shipments
summary: Open the reports of finalized shipments, email them to participants and replace a summary report
tags: [reports, finalize, email, downloads]
---

# Voir les expéditions finalisées

**Analyse → Voir les expéditions finalisées** liste chaque enquête
PT qui a au moins une expédition finalisée. Utilisez cette page
après la finalisation :

- pour ouvrir les rapports définitifs d'une expédition
- pour envoyer les rapports aux participants par e-mail
- pour remplacer le PDF d'un rapport de synthèse

Les participants peuvent déjà télécharger leurs rapports depuis
leur tableau de bord. Cette page ne modifie pas les rapports.

## Trouver une enquête PT

Le tableau affiche une ligne par enquête PT.

| Colonne | Contenu |
|---|---|
| Date de l'enquête PT | La date de l'enquête |
| Code de l'enquête PT | Le code de l'enquête |
| Code(s) de l'expédition | Les expéditions finalisées de l'enquête |
| Statut | Le statut de l'enquête |
| Action | **Voir les expéditions**, qui ouvre les expéditions de l'enquête |

- Choisissez un programme dans **Tous les types de programmes** pour
  ne lister que les enquêtes ayant une expédition finalisée de ce
  programme.
- Saisissez du texte dans **Rechercher un code d'enquête** ou
  **Rechercher un code** pour filtrer par code d'enquête ou par code
  d'expédition.

## Ouvrir les expéditions d'une enquête

1. Cliquez sur **Voir les expéditions** dans la colonne Action.
2. Les expéditions de l'enquête s'ouvrent sous la ligne, et le
   bouton devient **Masquer les expéditions**.
3. Chaque ligne d'expédition a ses propres boutons :
   - **Rapports définitifs** ouvre les rapports définitifs de
     l'expédition.
   - **Envoyer des rapports par e-mail** envoie les rapports de
     l'expédition à ses participants.
   - **Remplacer le rapport de synthèse** remplace le PDF du
     rapport de synthèse de l'expédition.

Une enquête peut contenir plusieurs expéditions. Chaque bouton
n'agit que sur l'expédition de sa ligne.

Quand vous revenez sur cette page, ePT ouvre l'enquête que vous avez
ouverte la dernière fois. La première fois, il ouvre l'enquête la
plus récente. Si tous les panneaux sont fermés, le premier bouton
**Voir les expéditions** pulse pour que vous le trouviez.

## Les rapports définitifs d'une expédition

**Rapports définitifs** ouvre la page *Vous consultez actuellement
les rapports concernant* suivie du code de l'expédition. Le bouton
**Rapports définitifs** des pages Évaluer, Générer les rapports et
Finaliser ouvre la même page.

| Élément | Effet |
|---|---|
| **Télécharger le rapport de synthèse** | Télécharge le PDF du rapport de synthèse |
| **Télécharger tous les rapports** | Télécharge un fichier ZIP avec le rapport de chaque participant |
| **Rapports des participants téléchargés** | Indique combien de participants ont téléchargé leur rapport, et combien ne l'ont pas encore fait |
| **Rapports de synthèse téléchargés** | Indique combien de participants ont téléchargé le rapport de synthèse |
| **Copier les e-mails : réussis** | Copie les adresses e-mail des participants qui ont réussi et de leurs gestionnaires de données |
| **Copier les e-mails : insatisfaisants** | Copie les adresses e-mail des participants aux performances insatisfaisantes et de leurs gestionnaires de données |
| **Copier les e-mails : PTCC** | Copie les adresses e-mail des PTCC actifs liés aux participants inscrits. Instances TB uniquement |

Le tableau des participants liste le résultat, le statut de réponse
et le rapport de chaque participant. Utilisez **Afficher les
filtres** pour le restreindre.

## Envoyer les rapports aux participants par e-mail

1. Ouvrez les expéditions de l'enquête.
2. Cliquez sur **Envoyer des rapports par e-mail** sur la ligne de
   l'expédition.
3. Confirmez. La question nomme l'expédition.

ePT met en file d'attente un e-mail par participant de l'expédition,
avec les liens vers le rapport du participant et le rapport de
synthèse. Le bouton devient gris une fois les e-mails en file
d'attente. Si les mêmes e-mails attendent encore dans la file, ePT
ne les ajoute pas une deuxième fois.

Les participants exclus, et ceux qui n'ont pas de rapport, ne
reçoivent pas d'e-mail. **Configurer → Suivi des tâches** affiche la
tâche d'envoi. **Configurer → E-mails non envoyés** affiche les e-mails
qui n'ont pas pu être envoyés.

## Remplacer un rapport de synthèse

1. Ouvrez les expéditions de l'enquête.
2. Cliquez sur **Remplacer le rapport de synthèse** sur la ligne de
   l'expédition.
3. Choisissez le nouveau PDF.
4. Vérifiez le fichier, puis cliquez sur **Confirmer le remplacement
   du rapport récapitulatif**.

Seuls les administrateurs autorisés à remplacer les rapports de
synthèse finalisés voient ce bouton. ePT refuse le remplacement
pour toute autre personne, et pour une expédition non finalisée. Les rapports des participants
ne changent pas.

## Conseils

- **N'envoyez les rapports par e-mail qu'une seule fois.** Chaque
  clic après l'envoi écrit de nouveau à tous les participants.
- **Pour corriger une erreur dans les rapports, ne finalisez pas de
  nouveau.** Une expédition finalisée est verrouillée. Remplacez le
  rapport de synthèse ici, ou modifiez le commentaire avec **Mettre
  à jour le commentaire** sur la page de finalisation.
