<p align="left">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/nomirax-logo-white.png">
    <img src=".github/nomirax-logo-dark.png" alt="NomiraX" height="44">
  </picture>
</p>

# wisecp-nomirax

**NomiraX integration for WiseCP.** Your customers keep opening and answering support tickets in your WiseCP client area; your agents answer them from [NomiraX](https://nomirax.com).

> **Status: in development.** There is no release yet. Watch this repository to hear when the first version is out.

## How it works

- A customer opens a ticket or replies in WiseCP → the ticket appears in NomiraX within seconds.
- An agent replies in NomiraX → the reply is added to the WiseCP ticket as a staff reply under the agent's own WiseCP staff account, and WiseCP sends its usual e-mail to the customer.
- Status, department and priority changes stay in step both ways.

The connector is an addon module that runs inside your WiseCP. Calls between WiseCP and NomiraX are signed (HMAC-SHA256) and retried when either side is unreachable. Your WiseCP admin credentials never leave your server.

## Requirements

- WiseCP 5.x
- A NomiraX account (every plan, from Starter) with the WiseCP integration connected

## Installation

Installation steps will be published with the first release.

---

## Türkçe

**WiseCP için NomiraX entegrasyonu.** Müşterileriniz destek taleplerini WiseCP müşteri panelinden açmaya ve yanıtlamaya devam eder; temsilcileriniz [NomiraX](https://nomirax.com) üzerinden yanıt verir.

> **Durum: geliştiriliyor.** Henüz sürüm yok.

- Müşteri WiseCP'de talep açar ya da yanıtlar → talep saniyeler içinde NomiraX'te görünür.
- Temsilci NomiraX'te yanıtlar → yanıt, temsilcinin kendi WiseCP personel hesabıyla talebe eklenir ve WiseCP müşteriye her zamanki e-postasını gönderir.
- Durum, departman ve öncelik değişiklikleri iki yönde de eşitlenir.

Desteklenen sürümler: 5.x. Tüm NomiraX paketlerinde (Starter'dan itibaren) kullanılabilir.

## License

[MIT](LICENSE)
