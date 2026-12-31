# AGENTS.md — Entwicklungsstandard 1.0

## Zusammenarbeit und Umfang
- Lies vor Änderungen die relevanten Projektdateien, aktuellen Branch und bestehenden Entscheidungen. Projektbezogene Ergänzungen unten und spezifischere AGENTS.md-Dateien gelten für ihren Bereich.
- Erfülle den Auftrag vollständig mit kleinen, überprüfbaren Änderungen. Erhalte bestehende Funktionen, Regeln, Design, Datenformate und Schnittstellen, sofern der Auftrag nichts anderes verlangt.
- Plane bei komplexen, riskanten oder mehrstufigen Aufgaben zuerst Änderungen, Risiken und Tests. Unterscheide gesicherte Fakten von Annahmen; weise auf Widersprüche hin. Frage nur bei einer echten Blockade oder einer notwendigen Entscheidung nach.
- Nutze bestehende Tools, Komponenten und Tests zuerst. Neue Abhängigkeiten, große Refactorings und Formatierungsänderungen nur bei begründetem Bedarf. Keine ungefragten Funktions-, Preis-, Marken- oder Versionsänderungen.

## Qualität und Sicherheit
- Prüfe den Diff und den aktuellen Stand vor jedem Commit bzw. PR. Bestehende fremde oder lokale Änderungen erhalten; keine unerwarteten Änderungen überschreiben.
- Führe die passenden vorhandenen Tests aus und prüfe betroffene Grenzfälle. UI: mobil/desktop bzw. native Zielgeräte, relevante Zustände, Lesbarkeit, Bedienbarkeit und reduzierte Bewegung. Reale Geräte- oder Browserprüfung ehrlich von statischen Tests unterscheiden.
- Tests mit Beispieldaten oder isolierten Testdiensten durchführen. Keine echten Buchungen, Nachrichten, Zahlungen oder produktiven Datenänderungen durch Tests auslösen.
- Keine Zugangsdaten, Tokens, private personenbezogene Daten oder Sessiondaten in Code, Git, Logs oder öffentlichen Artefakten. Nur bereits genehmigte Zugänge nutzen; Zugriffsbeschränkungen respektieren.
- Fehler untersuchen und sinnvoll beheben; nicht durch Abschalten von Tests oder Umgehen der Ursache kaschieren. Nicht ausgeführte oder fehlgeschlagene Prüfungen benennen.

## Auslieferung
- Vor einem Push Workflow-Trigger, Branch, Zielumgebung und Seiteneffekte prüfen; bei Unsicherheit einen isolierten Branch verwenden. Produktiv-Deployments, irreversible Aktionen und externe Veröffentlichungen nur entsprechend dem konkreten Auftrag; nie allein zur Demonstration auslösen.
- Nach autorisierter Veröffentlichung Ziel, Ausführungsstatus und tatsächliches Ergebnis prüfen. Ein Commit oder grüner Build ist kein Nachweis einer Live-Aktualisierung.
- Abschluss knapp berichten: Änderungen, Tests/Ergebnisse, offene Punkte und tatsächlicher Deployment-/Release-Status.

## Projektspezifische Ergänzung
### wiedeck.de
- README.md, TYPOGRAPHY.md und relevante Fach-Dokumente beachten. Statische Website unter public/, DE/EN und Hell/Dunkel konsistent halten.
- Original-MW-Logos, Arial/Georgia, bestehende Farben/Typografie, Bildqualität und Performance erhalten. Tennis-Schiri/TENNILO/JUXILO-Links und Produktstatus nur nach bestätigtem aktuellem Stand ändern.
- Restaurant-/Comedy-/Travel-/Projektinhalte redaktionell korrekt halten, persönliche Daten/Privatkontakte nicht in öffentliche Dateien übernehmen. Kontakt-/Redaktionsfunktionen nur mit Testdaten, kein realer Versand.
- Relevante Prüfungen: python3 scripts/check_mw_theme.py (aktuelle Voraussetzungen in mw-logo-qa.yml), php -l public/website-contact.php, node --check public/assets/website-contact.js, mobile/desktop DE/EN und Hell/Dunkel visuell prüfen; weitere Checks gemäß deploy.yml.
- deploy.yml main-Pfadfilter und manueller Upload; deploy-typography.yml separat. Reine Root-Dokumentation liegt außerhalb aktueller Upload-Pfade. Veröffentlichung nur entsprechend Auftrag, Live-Seite/Links überprüfen.
