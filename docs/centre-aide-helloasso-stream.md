# Comment fonctionne HelloAsso Stream ?

HelloAsso Stream permet à votre association d'organiser un live caritatif, seule ou avec un streamer. L'outil affiche à l'écran la progression de la collecte et une alerte animée à chaque nouveau don, en temps réel. C'est gratuit, comme tout HelloAsso 💙

⚠️ **Prérequis** :
- un **formulaire de don** ou une **campagne de crowdfunding** HelloAsso publiés 👉 [Comment créer un formulaire de don ?](#)
- dans ce formulaire, deux champs complémentaires facultatifs de type texte, `pseudo` et `message`, pour les afficher dans l'alerte (voir [étape 4](#4-personnaliser-vos-widgets))
- un logiciel de diffusion comme **OBS Studio** ou **Streamlabs**, qui diffuse ensuite vers la plateforme de votre choix (Twitch, YouTube, Discord…).

---

## 1. Créer votre espace Stream

Vous n'avez pas de demande à faire : votre espace est créé automatiquement avec votre compte HelloAsso.

1. Rendez-vous sur **[stream.helloasso.com](https://stream.helloasso.com/)** et cliquez sur **Se connecter avec HelloAsso**.
2. Connectez-vous avec votre compte HelloAsso, ou créez-le si vous n'en avez pas encore.
3. Votre espace Stream est prêt. Si une association vous a déjà invité avec cette adresse email, vous retrouvez directement ses streams.

💡 **Notre conseil** : configurez vos widgets et testez-les **au moins une semaine avant le live**. Vous aurez le temps de tout vérifier sereinement.

---

## 2. Créer un stream

Un **stream** est relié à un formulaire HelloAsso (don ou crowdfunding) et récupère ses dons en temps réel.

Depuis votre tableau de bord, cliquez sur **Ajouter un stream 🎮** et choisissez la méthode qui vous convient :

**🔗 Depuis mon association (recommandé)**, si vous êtes administrateur de l'association sur HelloAsso :
1. Cliquez sur **Connecter mon asso**, puis connectez-vous à votre compte HelloAsso et autorisez l'accès.
2. Sélectionnez votre formulaire de don ou de crowdfunding dans la liste.
3. Vérifiez le titre du stream (pré-rempli) et cliquez sur **Créer le stream**.

**⌨️ Manuellement**, si vous êtes streamer et que l'association vous a confié le lien de son formulaire :
1. Choisissez le **type de formulaire** : don ou crowdfunding.
2. Renseignez le **slug de l'association**, c'est-à-dire ce qui suit `helloasso.com/associations/` dans l'adresse du formulaire.
3. Renseignez le **slug du formulaire**, c'est-à-dire ce qui suit `/formulaires/don/` ou `/collectes/`.
4. Donnez un titre au stream et cliquez sur **Créer le stream**.
5. L'association doit ensuite **autoriser l'accès à ses dons**. Dans votre tableau de bord, copiez le lien du bouton 🔑 de votre stream et envoyez-le à un administrateur de l'association, qui devra se connecter à HelloAsso et valider. Cette étape n'est à faire qu'une fois par association : vos streams suivants pour elle sont autorisés automatiquement. En attendant, le stream s'affiche **« À autoriser »**.

⚠️ Si **« Token invalide »** s'affiche à côté d'un stream, l'autorisation de l'association a expiré. Cliquez sur 🔑 (ou envoyez le lien à l'association) pour la renouveler.

---

## 3. Définir vos objectifs

Dans la page d'édition du stream, section **🎯 Objectifs de collecte**, ajoutez un ou plusieurs paliers (par exemple 500 €, 1 000 €, 2 000 €). L'enregistrement est automatique.

Les widgets avancent vers le premier palier. Une fois celui-ci atteint, une animation de célébration se lance 🎉 et la barre repart vers le palier suivant. Quand le dernier palier est dépassé, la barre reste à 100 %.

---

## 4. Personnaliser vos widgets

Chaque stream propose 3 widgets, qui se mettent à jour automatiquement toutes les 10 secondes. Un aperçu s'affiche sous chaque widget pendant que vous le configurez.

| Widget | À quoi il sert | Ce que vous personnalisez |
|---|---|---|
| 🃏 **Carte de don** | Une carte qui présente votre cause : montant collecté, pourcentage de l'objectif, nombre de donateurs et bouton **Je participe**. Elle s'intègre aussi sur un site web. | Image, tag, titre, description, couleurs |
| 🎯 **Barre de don** | La progression de la collecte vers l'objectif en cours. | Texte central, couleurs du texte, de la barre et du fond |
| 🔔 **Alerte** | Un pop-up visuel et sonore à chaque nouveau don. | Image ou GIF, son, volume, durée, message |

Pour le message de l'alerte, vous pouvez utiliser les variables `{pseudo}`, `{amount}` (montant) et `{message}`. Par exemple : `Merci {pseudo} pour ton don de {amount} € !` Le bouton **👁️ Prévisualiser** vous permet de voir le résultat.

⚠️ **Pour afficher le pseudo et le message des donateurs**, ajoutez à votre formulaire HelloAsso deux **champs complémentaires** de type **texte**, **facultatifs**, nommés exactement :
- `pseudo`
- `message`

Les majuscules n'ont pas d'importance (`Pseudo` fonctionne aussi), mais le nom doit être identique : un champ intitulé « Votre pseudo » ne sera pas reconnu. Sans ces champs, l'alerte affiche « anonyme » à la place du pseudo et aucun message.

---

## 5. Intégrer les widgets dans OBS ou sur votre site

Sous chaque widget, vous trouverez son **URL**. Dans OBS Studio (le principe est le même dans Streamlabs) :

1. Dans **Sources**, cliquez sur **+** puis **Navigateur**, et donnez un nom à la source (par exemple « Barre de don »).
2. Collez l'URL du widget.
3. Indiquez une taille. Voici nos recommandations :
   - Barre de don : 800 × 60 px
   - Alerte : 600 × 400 px
   - Carte de don : 720 × 340 px
4. Placez le widget dans votre scène.

🌐 **Sur un site web** : copiez le **code iframe** proposé sous le widget carte de don (bouton **📋 Copier**), puis collez-le dans votre page.

---

## 6. Tester avant le live

Vous pouvez simuler des dons pour vérifier vos widgets, sans aucun paiement.

1. Dans la page d'édition du stream, activez l'interrupteur **🧪 Mode test**.
2. **Rechargez vos widgets** dans OBS (clic droit sur la source, puis **Actualiser**) pour qu'ils passent en mode test.
3. Renseignez un pseudo, un montant et un message, puis cliquez sur **💸 Simuler un don**. La barre, la carte et l'alerte réagissent comme pendant un vrai live.
4. Cliquez sur **🔄 Remettre à zéro** pour repartir de 0 €.
5. Quand vous avez terminé, désactivez le mode test et rechargez à nouveau vos widgets. Ils affichent alors les vrais dons.

⚠️ Pensez à désactiver le mode test avant le live : tant qu'il est actif, les vrais dons ne s'affichent pas.

---

## 7. Relire les dons pendant le live

Un message vous a échappé à l'antenne ? La **vue Live** affiche tous les dons reçus pendant votre direct.

1. Dans la page d'édition du stream, cliquez sur **🔴 Voir le direct**.
2. Cliquez sur **▶ Démarrer le live** au début de votre direct.
3. Chaque don s'affiche avec le pseudo, le montant, l'heure et le message. Les nouveaux dons arrivent automatiquement, et vous pouvez faire défiler la liste pour retrouver les plus anciens.
4. À la fin, cliquez sur **⏹ Terminer le live**.

⚠️ Seuls les dons reçus **après** avoir cliqué sur **Démarrer le live** apparaissent. Quand vous terminez le live, l'historique de la session est supprimé : pensez à relire les messages avant.

---

## 8. Gérer à plusieurs

Vous organisez le live avec un streamer ou une équipe ? Vous pouvez partager la gestion d'un stream ou d'un évènement.

Dans la section **👥 Administrateurs**, saisissez l'email de la personne et cliquez sur **＋ Ajouter**. Si elle n'a pas encore de compte, elle reçoit un email pour choisir son mot de passe.

Le créateur du stream ou de l'évènement est repéré par une ★. C'est la seule personne qui peut ajouter ou retirer des administrateurs.

---

## 9. Regrouper plusieurs streams dans un évènement

Plusieurs streamers collectent pour la même cause ? Créez un **évènement** (**Ajouter un évènement 👐**) et rattachez-y les streams concernés, dès leur création ou depuis leur page d'édition (section **📅 Événement parent**).

Le compteur de l'évènement additionne les dons de tous ses streams. L'évènement a ses propres objectifs, son widget **barre de don** et son widget **carte de don**. À la création d'un stream, vous pouvez aussi lui **appliquer le style de l'évènement parent**.

---

## Questions fréquentes

**Mes widgets ne bougent pas, que faire ?**
- Vérifiez que le mode test est bien désactivé, puis rechargez les widgets dans OBS.
- Vérifiez qu'aucun **« Token invalide »** ne s'affiche à côté du stream dans votre tableau de bord.
- Patientez quelques secondes : les widgets se mettent à jour toutes les 10 secondes environ.

**L'alerte affiche « anonyme » et aucun message.**
Votre formulaire HelloAsso n'a pas de champs complémentaires nommés `pseudo` et `message`, ou ils portent un autre nom. Ajoutez-les (type texte, facultatifs) : voir [étape 4](#4-personnaliser-vos-widgets).

**Je n'ai pas reçu l'email de confirmation.**
Regardez dans vos spams. Si le lien a expiré, reconnectez-vous : un nouvel email vous sera envoyé automatiquement.

**Un stream peut-il être relié à une campagne de crowdfunding ?**
Oui. Choisissez simplement « Crowdfunding » comme type de formulaire à la création du stream.

---

## 🚀 Pour aller plus loin

- [Comment configurer mes reçus fiscaux ?](#)
- [Quels sont les moyens de paiement acceptés sur HelloAsso ?](#)
- [Pourquoi et comment organiser un live caritatif ?](#)

Vous ne trouvez pas la réponse à vos questions ? [Écrivez-nous](#)
