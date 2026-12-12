# Anmeldung über das Vereinsportal (SSO)

Zusätzlich zur E-Mail/Passwort-Anmeldung können sich Admins und Entwickler (Rollen `management` und `technical_admin`, siehe `config/authorization.php`) über das Vereinsportal des VDBS e. V. anmelden (OIDC, Authorization Code + PKCE S256). Die Anbindung ist bewusst minimal gehalten und nur für die Anmeldung gedacht — kein laufender Zugriff auf das Vereinsportal danach, kein Single-Logout. Issue #117.

## Einrichtung durch den Betreiber

1. Im Vereinsportal unter „Konto → Anwendungen“ einen neuen OAuth-Client für BiblioCollect registrieren:
   - Redirect-URI: `{APP_URL}/anmelden/vereinsportal/rueckruf`
   - Scopes: `openid email profile`
2. In der `.env` von BiblioCollect:
   ```
   VEREINSPORTAL_SSO_ENABLED=true
   VEREINSPORTAL_BASE_URL=https://vereinsportal.vdb.schule
   VEREINSPORTAL_CLIENT_ID=…
   VEREINSPORTAL_CLIENT_SECRET=…
   ```
3. Für jedes Konto, das sich über das Vereinsportal anmelden soll, muss die BiblioCollect-E-Mail-Adresse mit der im Vereinsportal hinterlegten E-Mail-Adresse übereinstimmen (die Verknüpfung erfolgt automatisch beim ersten Login, siehe unten).

Ist `VEREINSPORTAL_SSO_ENABLED` nicht gesetzt oder `false`, erscheint kein Button auf der Anmeldeseite und die Routen antworten mit 404 — die bestehende E-Mail/Passwort-Anmeldung ist davon unberührt.

## Ablauf

1. `/anmelden/vereinsportal` erzeugt `state`, `nonce` und einen PKCE-Code-Verifier, merkt sich diese serverseitig in der Session (`SsoFlowSession`, zehn Minuten gültig, einmalige Verwendung) und leitet zum Vereinsportal weiter.
2. `/anmelden/vereinsportal/rueckruf` prüft `state`, tauscht den Autorisierungscode gegen ein ID-Token und validiert dessen Signatur (RS256 über JWKS), Issuer, Audience und `nonce` (`OidcClient`).
3. `VereinsportalAccountLinker` sucht ein bestehendes, nicht gesperrtes BiblioCollect-Konto mit genau dieser E-Mail-Adresse. Hat es eine der `eligible_roles` (`config('identity.vereinsportal_sso.eligible_roles')`), wird es angemeldet und die Vereinsportal-`sub`-Kennung zur Nachvollziehbarkeit gespeichert (`users.vereinsportal_sub`, `users.vereinsportal_linked_at`).
4. Jede Abweichung — Portal nicht erreichbar, abgelaufener/unpassender `state`, ungültiges ID-Token, kein passendes oder nicht berechtigtes Konto — führt zur selben allgemeinen Fehlermeldung auf der Anmeldeseite. Es wird bewusst nicht unterschieden, ob eine E-Mail-Adresse existiert oder nur die Rolle fehlt, damit sich darüber keine E-Mail-Adressen erraten lassen.
5. Ist das Vereinsportal schon beim Start des Anmeldevorgangs (Schritt 1) nicht erreichbar, bleibt die Anmeldeseite mit der E-Mail/Passwort-Anmeldung normal nutzbar; es gibt keinen rohen Serverfehler.

## Bewusst nicht gebaut

- Kein Single-Logout (eine BiblioCollect-Abmeldung meldet nicht zusätzlich vom Vereinsportal ab).
- Keine automatische Kontoanlage: Es muss vorher ein BiblioCollect-Konto mit passender E-Mail-Adresse und Rolle bestehen.
- Keine Übernahme von Rollen/Gruppen aus dem Vereinsportal — BiblioCollect verwaltet seine Rollen weiterhin selbst.
