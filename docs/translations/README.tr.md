<p align="center"><sub>
  <a href="README.ar.md">العربية</a> ·
  <a href="README.de.md">Deutsch</a> ·
  <a href="../../README.md">English</a> ·
  <a href="README.es.md">Español</a> ·
  <a href="README.fr.md">Français</a> ·
  <a href="README.it.md">Italiano</a> ·
  <a href="README.ja.md">日本語</a> ·
  <a href="README.ko.md">한국어</a> ·
  <a href="README.nl.md">Nederlands</a> ·
  <a href="README.pl.md">Polski</a> ·
  <a href="README.pt-BR.md">Português (BR)</a> ·
  <a href="README.ru.md">Русский</a> ·
  <b>Türkçe</b> ·
  <a href="README.zh-CN.md">简体中文</a>
</sub></p>

<p align="center">
  <a href="https://escalated.dev"><img src="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/logo.png" width="72" height="72" alt="Escalated"></a>
</p>

<h1 align="center">Escalated for Laravel</h1>

<p align="center">
  Laravel uygulamanıza eksiksiz bir yardım masası ekleyin.<br>
  Talepler, SLA'lar, eskalasyon kuralları, temsilci gelen kutusu ve müşteri portalı, hepsi kendi veritabanınızda çalışır.
</p>

<p align="center">
  <a href="https://escalated.dev"><b>Web sitesi</b></a> ·
  <a href="https://escalated.dev/docs"><b>Dokümantasyon</b></a> ·
  <a href="https://escalated.dev/cloud"><b>Cloud</b></a> ·
  <a href="../../CHANGELOG.md"><b>Değişiklik günlüğü</b></a>
</p>

<br>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/inbox-dark.png">
  <img src="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/inbox-light.png" alt="Escalated temsilci gelen kutusu: sayılarıyla kayıtlı görünümler, her talepte SLA geri sayımları ve öncelikler" width="100%">
</picture>

## Neler yapar

<table>
  <tr>
    <td width="40%">
      <h3>Temsilcilerinizin gün boyu çalışabileceği bir gelen kutusu</h3>
      Yazışma, dahili notlar, hazır yanıtlar ve SLA sayaçları tek ekranda. Talepler Mailgun, Postmark, SES veya IMAP üzerinden e-postayla da gelir.
    </td>
    <td width="60%">
      <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/ticket-dark.png">
        <img src="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/ticket-light.png" alt="Temsilci çalışma alanında yanıt düzenleyicisiyle açık bir talep">
      </picture>
    </td>
  </tr>
  <tr>
    <td width="60%">
      <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/dashboard-dark.png">
        <img src="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/dashboard-light.png" alt="Yanıt sürelerini, CSAT'i ve SLA ihlallerini gösteren yönetici rapor sayfası">
      </picture>
    </td>
    <td width="40%">
      <h3>Görebildiğiniz SLA'lar ve eskalasyon kuralları</h3>
      Mesai saatlerini dikkate alan, önceliğe göre yanıt ve çözüm hedefleri, hedef kaçtığında eskalasyon yapan veya talebi yeniden atayan kurallar ve ihlal raporları.
    </td>
  </tr>
  <tr>
    <td width="40%">
      <h3>Hazır bir müşteri portalı</h3>
      Müşteriler uygulamanızın içinde talep açar, yanıt verir ve durumu takip eder. Widget'ı tek bir script etiketiyle başka sitelere yerleştirebilirsiniz.
    </td>
    <td width="60%">
      <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/portal-dark.png">
        <img src="https://raw.githubusercontent.com/escalated-dev/escalated/main/docs/assets/readme/portal-light.png" alt="Müşteri portalındaki talep listesi">
      </picture>
    </td>
  </tr>
</table>

## Özellikler

<table>
<tr>
<td width="33%" valign="top">

**Talepler**
- Oluşturma, atama, yanıtlama, çözme, yeniden açma
- Yapılandırılabilir durum geçişleri
- Bir yanıtı yeni bir talebe ayırma
- Otomatik uyandırmalı erteleme
- Etiketler, ekler, etkinlik zaman çizelgesi

</td>
<td width="33%" valign="top">

**Temsilci çalışma alanı**
- Filtreler ve kayıtlı görünümlerle kuyruk
- Toplu işlemler ve dahili notlar
- Hazır yanıtlar
- Sıralı (round-robin) atamalı departmanlar
- Polling yedekli gerçek zamanlı güncellemeler

</td>
<td width="33%" valign="top">

**SLA'lar ve eskalasyon**
- Önceliğe göre yanıt ve çözüm hedefleri
- Mesai saatleri
- Otomatik ihlal tespiti
- Eskalasyon yapan, yeniden atayan veya bildirim gönderen kurallar

</td>
</tr>
<tr>
<td width="33%" valign="top">

**Müşteriler**
- Self servis portal: açma, yanıtlama, takip
- Özel bağlantılarla doğrulanmış misafir talepleri
- Gömülebilir widget, form veya canlı sohbet
- Bilgi bankası, açık veya kapalı

</td>
<td width="33%" valign="top">

**E-posta**
- Mailgun, Postmark, SES, IMAP üzerinden gelen e-posta
- Olay bazında bildirimler ve webhook'lar
- E-posta istemcilerinde doğru yazışma dizileri
- Markanıza uygun şablonlar

</td>
<td width="33%" valign="top">

**Yönetim ve erişim**
- Departmanlar, SLA politikaları, kurallar, raporlar
- Roller, izinler, iki faktörlü doğrulama, SSO
- Kendi yönetim panelinizin içinde yönetim ekranı
- Talep oluşturmak için temsilci API'si

</td>
</tr>
</table>

<p align="center"><sub><a href="../features.md">Tüm özellikler ayrıntılı olarak</a></sub></p>

<p align="center">
  <a href="https://laravel.com"><img src="https://img.shields.io/badge/Laravel_11--13-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Laravel 11 to 13"></a>
  <a href="https://www.php.net"><img src="https://img.shields.io/badge/PHP_8.2+-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.2+"></a>
  <a href="https://inertiajs.com"><img src="https://img.shields.io/badge/Inertia-9553E9?style=for-the-badge&logo=inertia&logoColor=white" alt="Inertia"></a>
  <a href="https://vuejs.org"><img src="https://img.shields.io/badge/Vue_3-4FC08D?style=for-the-badge&logo=vuedotjs&logoColor=white" alt="Vue 3"></a>
  <a href="https://packagist.org/packages/escalated-dev/escalated-laravel"><img src="https://img.shields.io/packagist/v/escalated-dev/escalated-laravel?label=Packagist&color=F28D1A&style=for-the-badge&logo=packagist&logoColor=white" alt="escalated-dev/escalated-laravel on Packagist"></a>
  <a href="https://www.npmjs.com/package/@escalated-dev/escalated"><img src="https://img.shields.io/badge/UI_on_npm-CB3837?style=for-the-badge&logo=npm&logoColor=white" alt="Shared Vue UI on npm"></a>
</p>

## Hızlı başlangıç

```bash
composer require escalated-dev/escalated-laravel
npm install @escalated-dev/escalated
php artisan escalated:install
php artisan migrate
```

Ardından `/support` adresini ziyaret edin. PHP 8.2+ ve Laravel 11.39 veya üstü gerekir. [Başlangıç kılavuzu](../getting-started.md) kullanıcı modeli kurulumunu ve erişim gate'lerini anlatır.

## Daha fazla bilgi

- [Tüm özellikler](../features.md) · [Başlarken](../getting-started.md) · [Kurulum](../installation.md)
- [Frontend entegrasyonu ve temalar](../frontend-integration.md) · [Özelleştirme](../customization.md)
- [Yapılandırma, barındırma modları, olaylar ve rotalar](../operations.md) · [Yapılandırma başvurusu](../configuration.md)
- [SLA politikaları](../sla-policies.md) · [Eskalasyon kuralları](../escalation-rules.md) · [Talep erişimi ve yönlendirme](../ticket-access-and-routing.md)
- [Gelen e-posta](../inbound-email.md) · [Widget'ı yerleştirme](../embedding-the-widget.md) · [Misafir erişimi](../guest-access.md)
- [Eklentiler](../plugin-sdk.md) · [Bültenler](../newsletters.md) · [Çoklu kiracılık](../tenancy.md)

Escalated, [Rails](https://github.com/escalated-dev/escalated-rails), [Django](https://github.com/escalated-dev/escalated-django), [NestJS](https://github.com/escalated-dev/escalated-nestjs), [AdonisJS](https://github.com/escalated-dev/escalated-adonis), [Symfony](https://github.com/escalated-dev/escalated-symfony), [Phoenix](https://github.com/escalated-dev/escalated-phoenix), [Go](https://github.com/escalated-dev/escalated-go), [.NET](https://github.com/escalated-dev/escalated-dotnet), [Spring](https://github.com/escalated-dev/escalated-spring), [WordPress](https://github.com/escalated-dev/escalated-wordpress) ve [Filament](https://github.com/escalated-dev/escalated-filament) için de kullanılabilir. Arayüz [escalated](https://github.com/escalated-dev/escalated) deposunda bulunur.

## Lisans

MIT. Copyright (c) Escalated.dev. Ayrıntılar için [LICENSE](../../LICENSE) dosyasına bakın.
