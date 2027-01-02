# Contrats et abonnements

## Premier essai

Sur une base de test, activez les modules Tiers, Contrats et Factures. Dans **Serveur MCP → Réglages**, conservez les domaines Tiers et Ventes. Ajoutez Produits et stocks pour les services catalogue et Référentiels pour les conditions de règlement. Gardez le mode compact.

1. Commencez en lecture seule. Demandez « Liste les prestations de ce client qui expirent dans les 30 jours. Distingue celles qui sont arrêtées, celles qui sont actives et les anomalies à vérifier. »
2. Dans **Autorisations**, choisissez **Contrats** pour le compte concerné si le maximum de l’entité le permet. Vérifiez aussi le profil de la connexion. Les droits Dolibarr de lecture, création, activation et désactivation restent nécessaires selon l’action. Les factures nécessitent leurs propres droits.
3. Vérifiez les [confirmations](DEMARRAGE.md#configurer-les-confirmations) et le plafond par document. Une fois la lecture seule levée pour l’essai, demandez une simulation avant la première écriture. Le profil Contrats ne peut ni valider une facture ni envoyer un courriel.
4. Demandez « Consulte l’aide sur les contrats et la récurrence. Vérifie mes droits et indique les opérations disponibles. » Utilisez les thèmes `contrats` et `recurrence` de `dolibarr_help`.

## Préparer puis modifier un contrat

- **Nouveau contrat**. Partez du tiers avec `contract_create` ou convertissez un devis signé ou une commande validée avec `contract_from_sale`. La conversion crée un brouillon lié. Si une commande existe déjà, partez de celle-ci. Pour une vente mixte, confirmez séparément le TTC complet et celui des services. Le matériel reste hors contrat. Vérifiez les liens antérieurs, notamment les factures saisies manuellement.
- **Brouillon**. Ajoutez ou remplacez des prestations simples avec `contract_save_line`. Pour un service du catalogue, vérifiez l’identifiant, la référence et le tarif. Contrôlez quantité, TVA et dates. Un contrat doit conserver au moins une ligne.
- **Validation**. Relisez toutes les pages de `contract_get` puis confirmez référence et TTC avec `contract_validate`. La référence peut changer. Activez chaque prestation concernée avec `contract_service` et sa date effective. La validation seule ne démarre pas le service.
- **Après validation**. Sur un contrat non signé, `contract_add_service` ajoute une prestation initiale. `contract_amend_service` permet de changer le prix, la quantité ou la fin prévue d’une ligne initiale ou active. Utilisez `end` pour une prolongation. Vérifiez le nouveau TTC global, lignes arrêtées comprises, et la dernière `revision`. Le changement de tarif ou de durée est consigné en note privée. Les factures passées restent inchangées.
- **En-tête**. `contract_update_header` change une donnée par appel, référence client ou date du contrat. Indiquez `draft=true` pour un brouillon. Une signature enregistrée bloque ces modifications. Traitez les avenants nécessitant une signature dans Dolibarr.
- **Arrêt**. Suspendez le modèle actif lié avant de modifier ou d’arrêter une prestation facturée automatiquement. Pour une seule ligne active, choisissez `contract_service` avec `stop`. La clôture globale `contract_close` vise **toutes les prestations restantes, même jamais activées**. Relisez le statut de chaque ligne.

Les écritures de contrat sont limitées à l’entité courante, à sa devise et à 99 lignes. Les compositions, taxes locales, lignes complexes et historiques incomplets peuvent nécessiter une intervention dans Dolibarr. Un blocage ne justifie jamais la création d’une facture libre de remplacement.

## Facturer seulement les prestations actives

Un contrat contient 100 € HT d’infogérance arrêtée et 50 € HT de supervision encore active. À 20 % de TVA, la supervision seule doit donner **60 € TTC**.

1. Identifiez la ligne active avec `contract_get`. Vérifiez les dates et les factures existantes.
2. Envoyez à `contract_billing_preview` le numéro technique du contrat, sa référence et la liste explicite des identifiants de prestations dans `line_ids`. Contrôlez les montants calculés par le serveur.
3. Après accord, passez les mêmes paramètres à `invoice_from_services`, avec `expected_revision` et `expected_total_ttc` tirés de la simulation. Relisez le brouillon. La validation et l’envoi restent séparés.

**Prorata journalier**. Pour facturer du 15 au 29 février 2024, donnez `start=2024-02-15`, `end=2024-02-29`, `cycle_start=2024-02-01` et `cycle_end=2024-02-29`. Les jours sont inclus. Le serveur applique 15/29 au prix unitaire HT et Dolibarr calcule les totaux. Pour 50 € HT à 20 %, le résultat est 25,86 € HT et 31,03 € TTC. Sans bornes de cycle, le tarif intégral est appliqué. Confirmez la convention du contrat avant d’utiliser un prorata.

Les prestations doivent être actives aujourd’hui et couvrir la période sélectionnée. Pour facturer des cycles successifs, datez chaque période dès la première facture. Une période commune, une ligne déjà liée sans dates fiables ou un modèle lié à la prestation bloquent la création. Une ancienne facture liée au seul en-tête peut bloquer tout le contrat. Les factures saisies sans aucun lien ne peuvent pas être reconnues automatiquement.

Le raccourci historique `invoice_from_contract` reste réservé à la première facture intégrale, sans ligne arrêtée, inactive ou expirée. Pour un contrat borné destiné à la récurrence, préférez la facture d’une période explicite avec `invoice_from_services`.

## Mettre en place une récurrence

1. Partez d’une facture standard liée ligne par ligne au contrat, au plein tarif. Une première facture au prorata ne définit pas le prix récurrent. Si le contrat commence en cours de mois, préparez ensuite la première période entière, sans recouvrement.
2. Avec `invoice_template_create`, confirmez référence, TTC, titre, prochaine date et fréquence. Sur un brouillon, transmettez `review.revision`. Si la condition de règlement manque, cherchez son identifiant avec `dictionary_list` et `payment_terms`. Le modèle est créé **suspendu**, avec génération en brouillon.
3. Relisez `invoice_template_list` avec `id` et `limit=100`. Contrôlez le tiers, les prestations et la prochaine période. Utilisez `invoice_template_schedule` avec `resume` et la révision relue uniquement après accord.
4. Vérifiez dans Dolibarr que la tâche planifiée de génération des factures récurrentes est activée et exécutée par un seul planificateur. Contrôlez le premier brouillon, sa période et son montant. Le MCP ne configure pas le serveur de tâches. Une suspension ne rappelle pas un traitement déjà démarré.

**Calendrier**. Un modèle à prix fixes par contrat, en prépaiement et en devise société. Date future du 1er au 28, fréquence de 1 à 12 mois. Un pas de 3 correspond à un trimestre et 12 à un an. `max_runs` désigne le nombre total de passages, passages déjà réalisés compris. Il peut rester de 1 à 240 passages ou une durée indéterminée avec 0 si toutes les prestations le permettent. La dernière période doit tenir entièrement dans les dates de validité.

**Passer de trois à cinq licences**. Suspendez le modèle avec `suspend`, modifiez la quantité de la prestation, puis ajustez la ligne du modèle avec `invoice_template_price`. Vérifiez chaque TTC après modification et relisez chaque révision. Pour ajouter ou retirer une prestation entière du modèle suspendu, utilisez `invoice_template_service` avec l’identifiant de ligne du contrat. La dernière prestation ne peut pas être retirée. Laissez le modèle suspendu si la récurrence prend fin. Pour changer le calendrier, utilisez `reschedule`. Reprenez uniquement après rapprochement du contrat et du modèle.

Chaque action constitue une opération distincte. Si une étape échoue, vérifiez l’état avant de continuer. Les modèles anciens sans liens fiables, les prix variables et les modèles avec validation automatique nécessitent une vérification dans Dolibarr. Les changements effectués directement dans Dolibarr ou par d’autres extensions ne passent pas par les contrôles du MCP.

## PDF et courriel

`contract_pdf_build` génère le PDF Strato manquant d’un contrat validé sans remplacer de fichier. Vérifiez la pièce et le destinataire avec `contract_email_preview`. Une nouvelle révision du contrat, un PDF altéré ou une identité du tiers modifiée imposent un nouveau contrôle dans Dolibarr.

L’envoi est facultatif. Pour l’autoriser, personnalisez le profil Contrats, ajoutez `contract_email_send` et activez les courriels MCP dans Réglages. Gardez la confirmation web. L’opération vérifie l’adresse du tiers, la référence et l’empreinte du PDF généré par le MCP, de 5 Mio maximum. Après un incident, consultez le journal et la messagerie avant toute autre tentative.

## Suivi et rentabilité

- `contract_alerts` renvoie une liste paginée à la demande. L’horizon par défaut est de 30 jours. Vérifiez les expirations, activations en retard, périodes non couvertes, doublons, écarts de tarifs et prestations sans lien de facturation. Une alerte ne prouve pas une dette. Aucun courriel de relance n’est programmé.
- `invoice_template_analysis` calcule le MRR HT en divisant le tarif HT de chaque modèle éligible par son intervalle en mois. L’ARR utilise le montant mensuel avant arrondi multiplié par 12. Les modèles actifs à démarrage futur sont inclus. Les modèles suspendus, terminés ou non comparables sont écartés. Un doublon peut gonfler le montant. Ce rythme théorique ne représente ni les encaissements ni le chiffre d’affaires garanti sur douze mois.
- `with_margins=true` exige les droits étendus de marge. Le calcul déduit les coûts d’achat des lignes selon leur quantité. Un coût manquant ou nul rend la marge indisponible. Les frais généraux et les temps techniciens non intégrés ne sont pas déduits.
