<p align="left">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/nomirax-logo-white.png">
    <img src=".github/nomirax-logo-dark.png" alt="NomiraX" height="44">
  </picture>
</p>

# wisecp-nomirax

**NomiraX integration for WiseCP 5.** Your customers keep opening and answering support tickets in your WiseCP client area; your agents answer them from [NomiraX](https://nomirax.com).

> **Status: 0.1.0, in testing.** The module is complete but has not yet been run on a live WiseCP. There is no release yet; install it on a test WiseCP first. See *To verify on a test install* below.

## How it works

- When a customer opens a ticket or replies in WiseCP (client area, e-mail, guest link), the ticket appears in NomiraX within a minute.
- When an agent replies in NomiraX, the reply is posted to the WiseCP ticket as a staff reply **with the agent's name as its author**, and WiseCP sends its usual "Ticket Answered" notice to the customer.
- The service the customer picked for the ticket (product, domain, status) is sent along and shown in NomiraX next to the ticket number.
- Closing and reopening stay in step both ways; a department change in WiseCP moves the ticket to the mapped NomiraX queue; a ticket deleted in WiseCP is closed (not deleted) in NomiraX.

The module works **only with an API key issued in NomiraX** (Integrations / WiseCP). Every call in both directions is signed with it (HMAC-SHA256 over `{timestamp}.{body}`). Inside WiseCP the module uses WiseCP's own documented admin REST API with a WiseCP API key you create; that key never leaves your server.

## Requirements

- WiseCP 5.x (PHP 8.2 or later) with the REST API (Pro or Business plan) and the cURL extension
- WiseCP's cron running (the module sends every minute, catches up every hour)
- WiseCP reachable over **https** from NomiraX (replies are posted to `{your WiseCP}/api/v1/nomirax/webhook`)
- A NomiraX account (every plan, from Starter)

## Installation

1. **NomiraX:** open *Integrations / WiseCP*, connect your panel, and copy the **NomiraX address** and the **API key** (it starts with `nxp_` and is shown once).
2. **WiseCP API key:** *Settings / API Credentials*: create an admin key with the scopes `Tickets/*` and `Clients/*`, owned by a staff account that may answer tickets.
3. Upload `coremio/modules/Addons/NomiraX` to the same path in your WiseCP (or zip that folder and upload it in the panel).
4. Enable **NomiraX** under *Addons* and open its settings: NomiraX address, NomiraX API key, this WiseCP's https address, the WiseCP API key, optionally the department IDs to send.
5. Open the module's page and press **Test connection**. NomiraX receives your staff list, departments and the reply address.
6. **NomiraX:** on the integration's *Staff* tab map each WiseCP staff account to its NomiraX agent (same e-mail addresses match automatically), and map departments to queues.

## To verify on a test install

The WiseCP developer documentation describes a few things only in prose; check these once on a test install:

- the webhook route `POST /api/v1/nomirax/webhook` answers without a WiseCP key (route registered with `public = true` in `router.php` and `hooks.php`);
- the field names the admin API returns for tickets, messages, staff and the linked service (the module reads several spellings);
- the `attachments` format of a staff reply (if WiseCP refuses it, the reply is posted without the files and says so).

## What the module stores

Its runtime state lives in `storage/` inside the module folder (outbox, acknowledged messages, deliveries, a random encryption secret), protected by `.htaccess`. The two API keys are stored encrypted with that secret (AES-256-GCM).

---

## Türkçe

**WiseCP 5 için NomiraX entegrasyonu.** Müşterileriniz destek taleplerini WiseCP müşteri panelinden açmaya ve yanıtlamaya devam eder; temsilcileriniz [NomiraX](https://nomirax.com) üzerinden yanıt verir. Yanıt WiseCP'de temsilcinin adıyla görünür; müşterinin talep için seçtiği hizmet de NomiraX'e gelir.

> **Durum: 0.1.0, test aşamasında.** Önce bir test WiseCP'sine kurun.

### Kurulum

1. **NomiraX:** *Entegrasyonlar / WiseCP*'yi açın, panelinizi bağlayın; NomiraX adresini ve API anahtarını (`nxp_`) kopyalayın.
2. **WiseCP:** *Ayarlar / API Kimlik Bilgileri*'nde `Tickets/*` ve `Clients/*` yetkili bir yönetici anahtarı oluşturun.
3. `coremio/modules/Addons/NomiraX` klasörünü WiseCP'nize yükleyin, eklentiyi etkinleştirip ayarlarını girin.
4. Modül sayfasında **Test connection**'a basın; NomiraX'te personel ve departman eşlemelerini yapın.

## License

[MIT](LICENSE)
