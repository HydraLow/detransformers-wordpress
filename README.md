# Les Détransformers – site vitrine WordPress

> « Deviens un Détransformer : goûte au plaisir sain et malin ! »

Site vitrine WordPress de l'association **Les Détransformers**, qui sensibilise les enfants et les jeunes à une alimentation saine, responsable et respectueuse de l'humain et de la nature : apprendre à mieux manger en s'amusant.

Devoir final « Création d'un site vitrine » – BUT MMI, IUT de Sénart-Fontainebleau.
Site de référence de l'association (groupe J) : <https://but1.mmi-iutsf.org/S1/2026_S1/groupe_j/index.html>

> Association, coordonnées et réseaux sociaux fictifs : projet étudiant.

---

## Contenu du site

| Élément | Détail |
|---|---|
| **Accueil** | Hero, mission (vidéo YouTube), 3 piliers (Apprendre / Jouer / Protéger), héros, actions, 2 dernières actualités, appel à l'action |
| **À propos** | Présentation, histoire, mission et objectifs, 6 valeurs, fiches des 4 héros, équipe (5 membres), fonctionnement |
| **Nos activités** | Ateliers scolaires, fiches de mission, jeux éducatifs, engagement citoyen |
| **Actualités** | Grille d'articles avec pagination (page des articles WordPress) |
| **Articles** | « Notre passage dans les écoles » et « Lancement d'une pétition citoyenne », avec image de couverture |
| **Contact** | Formulaire Contact Form 7 (nom et prénom, e-mail, objet, message, bouton Envoyer) et coordonnées |
| **Menu** | Bloc Navigation « Menu principal », bouton Contact mis en avant, menu burger sur mobile |
| **Pied de page** | Logo, présentation, navigation, liens « Agir », coordonnées, réseaux sociaux, copyright |

## Choix techniques

- **WordPress 7.1** installé en local avec **Local** (PHP 8.2, nginx, MySQL 8.4).
- **Thème sur mesure « Les Détransformers »** (thème bloc / Full Site Editing), sans constructeur de pages :
  - `theme.json` : palette (vert profond `#004236`, vert sapin `#0B4D41`, vert feuille `#4A8F4F`, jaune `#FFD54A`, orange `#FF8C5A`, crème `#FFFDF9`), typographies, tailles fluides, styles des boutons ;
  - `templates/` et `parts/` : gabarits des pages, en-tête et pied de page modifiables dans *Apparence → Éditeur* ;
  - `style.css` : cartes « héros », sections, grilles, formulaire, responsive, animations discrètes (désactivées si l'utilisateur préfère réduire les animations).
- **Typographies** : *Freude* (police du site original, titres) et *Nunito* (texte).
- **Une seule extension** : **Contact Form 7** pour le formulaire. La version 6.1.7 est utilisée, car la 6.2 exige PHP 8.3.
- `wp-content/mu-plugins/detransformers-setup.php` : script d'installation qui a appliqué les réglages (langue, titre, slogan, fuseau, permaliens), installé Contact Form 7, importé les médias et créé les pages, articles, menu et formulaire. Il est inactif une fois l'installation terminée.

## Arborescence du dépôt

```
wp-content/
  themes/detransformers/        thème sur mesure
  mu-plugins/                   script d'installation
  uploads/2026/11/              médias du site (logo, photos, mascottes)
database/detransformers.sql     export de la base (sans mots de passe ni sessions)
captures/                       captures d'écran des étapes de réalisation
```

Le cœur de WordPress n'est pas versionné : il se télécharge gratuitement sur wordpress.org.

## Réinstaller le site

1. Dans **Local**, créer un site nommé `les-detransformers` (domaine `les-detransformers.local`, environnement *Preferred*).
2. Copier le dossier `wp-content/` du dépôt dans `app/public/` du site, en remplaçant les fichiers existants.
3. Ouvrir l'onglet **Database** de Local, puis **Open Adminer**, et importer `database/detransformers.sql`.
4. L'export ne contient aucun mot de passe. Pour en définir un, ouvrir **Site shell** dans Local et taper :
   `wp user update loic-detra --user_pass="nouveau-mot-de-passe"`
5. Si Contact Form 7 n'apparaît pas, l'installer depuis *Extensions → Ajouter* (version compatible avec la version de PHP du site).

## Captures d'écran

Le dossier `captures/` contient les étapes de réalisation : création du site dans Local, tableau de bord, réglages, thème, extension, pages, menu, articles, formulaire et résultat final (ordinateur et mobile).

## Crédits

- Identité, textes de référence, logo, mascottes et portraits : association Les Détransformers (projet du groupe J, BUT MMI 2026).
- Équipe : Joanna Morim, Renzo Serdot-Omer, Lina El Barhdadi, Andreï Acquart, Rayan.
- Réalisation WordPress : Loïc Peiny.
