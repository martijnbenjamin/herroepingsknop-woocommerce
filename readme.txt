=== Herroepingsknop voor WooCommerce ===
Contributors: 072design
Tags: herroepingsrecht, herroepingsknop, woocommerce, webshop, consumentenrecht
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Wettelijk verplichte digitale herroepingsfunctie voor je webshop. Knop, formulier, bevestiging en ontvangstbevestiging met vastgelegd tijdstip. Gratis, gemaakt door 072DESIGN.

== Description ==

Sinds 19 juni 2026 (EU-Richtlijn 2023/2673) moet een klant zijn online bestelling net zo makkelijk kunnen herroepen als plaatsen. Deze plugin regelt de technische kern: een herroepingsknop, een formulier, een aparte bevestigingsstap en een automatische ontvangstbevestiging per e-mail met vastgelegd tijdstip.

Kenmerken:

* Herroepingsformulier als blok in de blokeditor, via de shortcode `[herroepingsformulier]` of de route `/herroeping/`.
* Twee-staps-flow: invullen, controleren en bevestigen, klaar.
* Automatische bevestiging naar de klant en een melding naar de webshop, met vastgelegd tijdstip.
* Elke herroeping vastgelegd in het beheer onder "Herroepingen".
* Aanpasbaar aan de huisstijl: accentkleur en optioneel logo.
* Knop als blok, via de shortcode `[herroepingsknop]` of als eenvoudige link onder de footer.
* Werkt met en zonder WooCommerce. Met WooCommerce staat er in Mijn account een knop Herroepen bij de bestelling, met een vooringevuld formulier.
* Sluit aan op de privacytools van WordPress: gegevens uit herroepingen exporteren en wissen, en een tekstvoorstel voor het privacybeleid.
* Nonce en honeypot tegen spam. Geen externe diensten, geen tracking, geen licentiekosten.

Liever laten regelen? 072DESIGN installeert en configureert de plugin voor je in je eigen huisstijl. Kijk op https://072design.nl.

== Installation ==

1. Upload de map naar `wp-content/plugins/`.
2. Activeer de plugin in je WordPress-beheer.
3. De plugin zet een conceptpagina klaar met het herroepingsformulier erop. Volg de melding in je beheer: publiceer de pagina en zet de link in je footermenu.
4. Ga naar Instellingen, Herroepingsfunctie en vul shopnaam, e-mailadres, accentkleur en eventueel een logo in.

Liever zelf plaatsen? Gebruik de blokken Herroepingsformulier en Herroepingsknop, of de shortcodes `[herroepingsformulier]` en `[herroepingsknop]`.

== Frequently Asked Questions ==

= Heb ik WooCommerce nodig? =
Nee. De plugin werkt op elke WordPress-webshop. Met WooCommerce koppelt hij de bestelling als bestelnummer en e-mail matchen.

= Voldoe ik hiermee juridisch volledig? =
De plugin dekt de technische kern (knop, formulier, bevestiging, tijdstip). Voor volledige juridische zekerheid blijf je zelf verantwoordelijk en controleer je de actuele wettekst.

= Is er support? =
De plugin is gratis en wordt as-is aangeboden. Wil je het zonder gedoe geregeld hebben, dan installeert 072DESIGN het voor je. Zie https://072design.nl.

== Screenshots ==

1. Het herroepingsformulier op je site.
2. De instellingen in je WordPress-beheer.

== Changelog ==

= 1.5.0 =
* WooCommerce: knop Herroepen per bestelling in Mijn account. De ingelogde klant komt op het formulier met naam, e-mailadres, bestelnummer en besteldatum al ingevuld, en de herroeping wordt aan die bestelling gekoppeld. In te stellen tot hoeveel dagen na het afronden de knop zichtbaar is; 0 zet hem uit.
* Privacytools van WordPress: de gegevens uit herroepingen gaan mee in een export van persoonsgegevens. Bij een verwijderverzoek blijven herroepingen standaard bewaard; wissen is aan te zetten in de instellingen.
* Tekstvoorstel voor het privacybeleid in de beleidsgids van WordPress.
* Blokeditor: de blokken Herroepingsformulier en Herroepingsknop, naast de bestaande shortcodes.
* Nieuwe installatie: de plugin zet een conceptpagina met het formulier klaar en toont in het beheer wat er nog moet gebeuren (pagina publiceren, link plaatsen). De link onder de footer staat bij een nieuwe installatie uit. Bestaande installaties veranderen niet.

= 1.4.0 =
* Een herroeping wordt één keer verwerkt. Verversen van de bevestigingspagina of een dubbele klik geeft geen tweede herroeping en geen tweede mail meer.
* Lukt het versturen van de bevestigingsmail niet, dan staat dat op de bevestigingspagina, in de melding aan de webshop en bij de herroeping in het beheer.
* Het beheer toont per herroeping de volledige verklaring en of de bevestigingsmail is verstuurd. Een herroeping is in het beheer niet meer te bewerken.
* Grens aan de lengte van de velden en aan het aantal herroepingen per uur per verbinding en per e-mailadres. Verwerken kan alleen nog via het bevestigscherm.
* WooCommerce: de bestelling wordt ook gevonden als er tekst om het nummer staat, krijgt een notitie en is te openen vanuit de melding. De link naar het dashboard in de melding werkt nu.

= 1.3.0 =
* Taalvariaties: instelbare taal (Nederlands / Engels) voor het formulier, de bevestigings- en meldingsmail. Standaard afgeleid van de site-taal. Uit te breiden met extra talen.

= 1.2.0 =
* Eerste publieke release: formulier op een eigen pagina, twee-staps-flow, huisstijl per shop, footer-link en shortcodes, optionele WooCommerce-koppeling.
