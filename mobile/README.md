# Ayo — projet mobile (Capacitor)

Enveloppe native du front (`../web`) pour publication sur Google Play et l'App Store,
via [Capacitor](https://capacitorjs.com/). Le contenu web est **copié dans l'app** (pas
chargé depuis une URL distante) — nécessaire pour passer la review Apple, qui rejette les
apps qui ne sont qu'un site web dans une coquille.

## État actuel (vérifié dans cet environnement)

- **Android** : build local réussi (`BUILD SUCCESSFUL`, APK de 4,9 Mo généré). Icônes et
  écran de démarrage générés à partir du logo, toutes densités (mdpi → xxxhdpi), icône
  adaptative (Android 8+) avec fond de marque `#14181B`.
- **iOS** : projet Xcode généré (`ios/App/App.xcworkspace`), icône et écran de démarrage en
  place. **Compilation non testée** — nécessite Xcode, donc un Mac. Cet environnement est
  Windows, impossible d'aller plus loin ici sur cette partie.

## Prérequis

- Node.js + npm (déjà présents)
- Android : JDK 17+, Android SDK (`ANDROID_HOME`) — déjà configurés ici
- iOS : macOS + Xcode + CocoaPods — **à faire sur un Mac**

## Rebuild après une modif du front (`web/`)

```bash
cd mobile
npx cap sync          # recopie web/ dans android/ et ios/
```

## Android — build local

```bash
cd mobile/android
./gradlew assembleDebug              # APK de test (non signé release) — voir outputs/apk/debug/
./gradlew bundleRelease              # AAB pour Play Store — nécessite une clé de signature (voir ci-dessous)
```

### Signature pour la publication (Play Store)

Play Store exige un App Bundle (`.aab`) signé avec une clé de release (jamais celle de debug).

```bash
keytool -genkey -v -keystore ayo-release.keystore -alias ayo -keyalg RSA -keysize 2048 -validity 10000
```

Configurer ensuite `android/app/build.gradle` (bloc `signingConfigs`) avec le chemin du
keystore et les mots de passe — **ne jamais committer le keystore ni les mots de passe**.

## iOS — sur un Mac

```bash
cd mobile
npx cap sync ios
cd ios/App
pod install
open App.xcworkspace     # puis Product > Archive dans Xcode pour soumettre à l'App Store
```

## Icônes / écran de démarrage

Sources dans `resources/` (générées depuis `../web/assets/logo.png`, sans le texte
"food delivery", sur fond `#14181B`). Pour régénérer après un changement de logo, relancer
les scripts Python utilisés pour cette première génération (icônes Android : script dédié
par densité ; iOS : `resources/icon.png` en 1024×1024 copié directement dans
`ios/App/App/Assets.xcassets/AppIcon.appiconset/`).

## Avant de soumettre aux stores

- [ ] Compte Apple Developer (99$/an) et Google Play Console (25$ une fois)
- [ ] Captures d'écran par taille d'appareil exigée
- [ ] Description, mots-clés, catégorie
- [ ] Politique de confidentialité publique — déjà en place : `https://ayo.jobivoire.com/privacy.html`
- [ ] Compiler avec les vraies clés CinetPay si passage en production réelle
- [ ] Notifications push natives (APNs/FCM) — le Web Push actuel fonctionne dans la WebView
      Capacitor, mais des notifications 100% natives (icône, badge sur l'icône d'app) demandent
      le plugin `@capacitor/push-notifications` — pas encore ajouté

## Notifications push natives (FCM / APNs)

Plugin `@capacitor/push-notifications` installé et synchronisé (`npx cap sync`).
Côté code tout est prêt : permission demandée après connexion, token envoyé à
`POST /push/device`, tap sur notification → suivi de commande. Il manque les
credentials, à fournir par le propriétaire des comptes (jamais commités) :

### Android — Firebase Cloud Messaging
1. Créer un projet Firebase, ajouter une app Android `com.jobivoire.ayo`.
2. Télécharger `google-services.json` et le placer dans `mobile/android/app/`
   (le build l'applique automatiquement s'il est présent ; sans lui, l'app
   compile et le push reste simplement inactif).
3. Côté serveur : générer une clé de compte de service (Paramètres du projet >
   Comptes de service), la déposer hors webroot et renseigner `FCM_PROJECT_ID`
   + `FCM_SERVICE_ACCOUNT_JSON` dans le `.env` de l'API.

### iOS — APNs
1. Compte Apple Developer : activer la capability **Push Notifications** sur
   l'App ID `com.jobivoire.ayo` (l'entitlement `aps-environment` et le mode
   background `remote-notification` sont déjà dans le projet).
2. Créer une clé APNs (.p8) dans Certificates, Identifiers & Profiles > Keys.
3. Côté serveur : déposer la .p8 hors webroot et renseigner `APNS_KEY_PATH`,
   `APNS_KEY_ID`, `APNS_TEAM_ID`, `APNS_ENV` (`sandbox` en test, `production`
   pour TestFlight/App Store) dans le `.env` de l'API.
