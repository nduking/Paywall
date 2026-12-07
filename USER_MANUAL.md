# PressPaywall — System Setup, Administration & User Manual

**Plugin Name:** PressPaywall  
**Version:** 2.3.0  
**Target Audience:** Site Administrators, Editors, Enterprise Corporate Clients & Developers  
**Platform:** WordPress 5.8+ (PHP 7.4 - 8.3 compatible)  

---

## Table of Contents

1. [Introduction & System Overview](#1-introduction--system-overview)
2. [Installation & Automated Setup](#2-installation--automated-setup)
3. [Visual Customization & Brand Identity](#3-visual-customization--brand-identity)
4. [Paywall Engine & Content Gating Rules](#4-paywall-engine--content-gating-rules)
   - Global Paywall Master Controls
   - Progressive 4-Stage Metered Reader Journey
   - Category & Tag Restriction Rules
5. [B2C Individual Subscriptions & Multi-Currency](#5-b2c-individual-subscriptions--multi-currency)
   - Pricing Cycles & Tiers
   - Dual Currency: USD ($) & NGN (₦)
6. [B2B Corporate Wholesale Subscriptions](#6-b2b-corporate-wholesale-subscriptions)
   - Corporate Hierarchy & Domain Whitelisting
   - Dynamic Volume Discount Calculators
   - Self-Service Corporate Portal
   - B2C to B2B Upgrade Flow
   - Admin B2B Directory Management
7. [Payment Gateways Setup](#7-payment-gateways-setup)
   - Stripe & PayPal
   - Paystack & Flutterwave
   - Dev/Testing Mock Gateway
8. [Discounts, Promo Codes & Audience Banners](#8-discounts-promo-codes--audience-banners)
9. [User Directory & One-Click CSV Exports](#9-user-directory--one-click-csv-exports)
   - Quick CSV Export Toolbar (Active, Expired, About-to-Expire)
   - Export Formats (Standard, Lifecycle, Migration Backup)
10. [Admin Password Controls & User Management](#10-admin-password-controls--user-management)
    - Direct Password Reset Modal & Generator
    - Force Password Change on Next Login
    - Instant Reset Link Email Dispatch
11. [Automated Messaging & Customizable Email Templates](#11-automated-messaging--customizable-email-templates)
    - Welcome, Invoices, Renewal Alerts, Expired & Password Reset
    - Template Tags & Placeholders Guide
12. [Reports, Reading Journeys & Conversion Funnels](#12-reports-reading-journeys--conversion-funnels)
13. [Frontend Shortcodes Reference](#13-frontend-shortcodes-reference)
14. [Security, Performance & Uninstallation](#14-security-performance--uninstallation)

---

## 1. Introduction & System Overview

**PressPaywall** is an enterprise-grade digital publishing paywall, metered gating system, and reader revenue engine for WordPress. It is designed to monetize high-value editorial content through:

- **Soft & Hard Paywalls:** Flexible metering based on article read counts, categories, and tags.
- **Audience Segmentation:** Free guest readers, registered accounts, individual B2C subscribers, and corporate B2B multi-seat accounts.
- **Dual Currency:** Seamlessly toggles between global payments in USD ($) and localized African payments in Nigerian Naira (NGN ₦) with automated timezone detection.
- **B2B Wholesale:** Corporate license sales with bulk seat discounts, company portals, and instant domain whitelisting.
- **Automated Lifecycle Communications:** Transactional emails for welcoming readers, sending renewal reminders, alerting expired subscribers, and handling secure password resets.

---

## 2. Installation & Automated Setup

### 2.1 System Requirements
- WordPress 5.8 or higher
- PHP 7.4, 8.0, 8.1, 8.2, or 8.3
- MySQL 5.7+ or MariaDB 10.3+
- Active SSL certificate (HTTPS required for live payment gateways)

### 2.2 Activation
1. Upload the plugin folder to your `/wp-content/plugins/` directory (or upload the `.zip` archive via **Plugins → Add New → Upload Plugin**).
2. Activate **PressPaywall** through the WordPress Plugins menu.
3. Upon activation, PressPaywall automatically provisions five core pages (if not already existing):
   - **Login** (`/login/`): Contains `[presspaywall_login]`
   - **Sign Up** (`/signup/`): Contains `[presspaywall_signup]`
   - **My Account** (`/profile/`): Contains `[presspaywall_profile]`
   - **Pricing Plans** (`/pricing/`): Contains `[presspaywall_pricing]`
   - **B2B Dashboard** (`/b2b-dashboard/`): Contains `[presspaywall_b2b]`
4. A daily cron task (`presspaywall_daily_cron`) is automatically scheduled to monitor subscription expiries and trigger automated notification emails.

---

## 3. Visual Customization & Brand Identity

Navigate to **PressPaywall → Settings → Visual Customization** to tailor the reader experience to match your brand:

- **Primary Accent Color:** Controls checkout buttons, pricing toggle pills, selection highlights, active tabs, and modal badges (e.g., `#2563eb`).
- **Button Text Color:** Sets font color for action buttons (defaults to `#ffffff`).
- **Paywall Background Color:** Sets modal backdrop color and overlay shades (defaults to deep navy `#0f172a`).
- **Custom Logo URL:** Upload your publication logo via the WordPress Media Library. This logo is automatically rendered on frontend paywall gates, login forms, subscription receipts, and user account portals.
- **Overlay Opacity:** Configure background opacity from 0.50 to 1.00 for content blur and paywall gates.

---

## 4. Paywall Engine & Content Gating Rules

Navigate to **PressPaywall → Settings → General Settings & Content Rules**.

### 4.1 Global Paywall Master Controls
- **Enable Paywall Globally:** Master switch that activates or deactivates content gating across the entire website.
- **Enable Soft Metered Wall:** When checked, guests and free readers can read a designated number of free articles before being locked out.
- **Free Article Limit:** Number of free articles granted per reset cycle (e.g., `3` free stories).
- **Reset Period:** Choose between `Monthly`, `Weekly`, or `Daily` view reset intervals.

### 4.2 Progressive 4-Stage Metered Reader Journey
When metered gating is active, unauthenticated visitors progress through a high-conversion 4-stage funnel:
1. **Stage 1 (1st Article):** Completely free to read without any interruption.
2. **Stage 2 (2nd Article):** A non-dismissible blur prompts a quick **Guest Registration** (First Name & Email) to preserve reading cookies.
3. **Stage 3 (3rd Article):** Prompts **Profile Completion** (Last Name, Phone, and Company) to build reader demographic data.
4. **Stage 4 (4th Article & beyond):** Hard paywall locks content with pricing tiers and direct checkout links.

### 4.3 Category & Tag Restriction Rules
PressPaywall allows precise targeting of premium editorial content:
- **Paywalled Categories:** Select one or more post categories (e.g., *Investigations*, *Exclusive Reports*, *Premium Insights*). Only posts assigned to these categories are gated; all other posts remain 100% open.
- **Paywalled Tags:** Select specific tags (e.g., *Deep Dive*, *Executive Briefing*). Posts matching these tags are locked automatically regardless of category.
- **Content Bypass:** Paid individual subscribers, corporate B2B members, and WordPress administrators automatically bypass all restrictions.

---

## 5. B2C Individual Subscriptions & Multi-Currency

Navigate to **PressPaywall → Settings → Individual (B2C) Plans**.

### 5.1 Plan Cycles & Tiers
You can activate and customize up to 5 subscription billing intervals:
- **Monthly** (e.g., $9.99 / ₦7,999)
- **Quarterly** (e.g., $24.99 / ₦19,999)
- **Biannually** (e.g., $44.99 / ₦35,999)
- **Annually** (e.g., $79.99 / ₦59,999)
- **Lifetime** (e.g., $199.99 / ₦149,999)

Each tier allows custom Plan Titles, Descriptions, Call-To-Action button labels, and feature checklist bullet points.

### 5.2 Dual Currency Engine (USD & NGN)
- **Smart Timezone Detection:** Visitors located in Nigerian timezones automatically see pricing in Nigerian Naira (**NGN ₦**). All other international readers default to **USD ($)**.
- **Interactive Currency Switcher:** Readers can manually toggle between currencies on the pricing page (`[presspaywall_pricing]`) with dynamic price calculation.

---

## 6. B2B Corporate Wholesale Subscriptions

Navigate to **PressPaywall → Settings → Corporate (B2B) Plans**.

### 6.1 Corporate Hierarchy & Domain Whitelisting
PressPaywall includes an enterprise wholesale module for organizations buying access for teams:
- **Corporate Admin:** The purchaser who manages seats, invites team members, and pays the subscription fee.
- **Corporate Members:** Employees who receive 100% bypass access at zero personal cost.
- **Automated Domain Whitelisting:** Corporate admins specify approved domain names (e.g., `acme.com`). Any employee who registers with an `@acme.com` email address is automatically linked to the company account and granted premium access without consuming manual invitation links.

### 6.2 Volume Discount Rules & Pricing Calculator
- **Base Price Per Seat:** Baseline rate charged per team seat (e.g., $49.99 or ₦39,999/year).
- **Discount Threshold:** The number of seats required to trigger high-volume savings (e.g., 10 seats).
- **Low Discount Rate (%):** Discount applied below the threshold (e.g., 5%).
- **High Discount Rate (%):** Discount applied at or above the threshold (e.g., 10% or 20%).
- The frontend corporate signup form features a real-time calculator that dynamically displays bulk savings to the buyer.

### 6.3 Self-Service Corporate Portal
Corporate admins access the `[presspaywall_b2b]` dashboard on `/b2b-dashboard/` to:
- Monitor total, used, and remaining seat quotas.
- Add or remove team members.
- Dispatch single or bulk email invitations.
- Manage domain whitelists.
- View group subscription expiry dates.

### 6.4 B2C to B2B Account Upgrade Flow
Individual B2C subscribers can seamlessly transition to a Corporate Admin account from **My Account → Upgrade Account**, configuring team seat limits and domain whitelists without creating a separate login.

---

## 7. Payment Gateways Setup

Navigate to **PressPaywall → Settings → Payment Gateways**.

### 7.1 Webhooks (all gateways)
Each gateway has its own webhook URL, shown on the settings page next to that gateway. With the webhook set up, a payment is applied even if the reader closes the browser tab straight after paying. Refunds and chargebacks are applied too. Each payment is applied only once, whether the reader's browser or the webhook reports it first.

| Gateway | Webhook URL | What to set up |
|---|---|---|
| Stripe | `https://yoursite.com/wp-json/presspaywall/v1/webhook/stripe` | Add the URL in Stripe → Developers → Webhooks and paste the **Signing Secret** (`whsec_…`) into PressPaywall. |
| PayPal | `https://yoursite.com/wp-json/presspaywall/v1/webhook/paypal` | Add the URL to your app in the PayPal Developer Dashboard and paste the **Webhook ID** into PressPaywall. |
| Paystack | `https://yoursite.com/wp-json/presspaywall/v1/webhook/paystack` | Paste the URL into Paystack → Settings → API Keys & Webhooks. Nothing else is needed: events are signed with your secret key. |
| Flutterwave | `https://yoursite.com/wp-json/presspaywall/v1/webhook/flutterwave` | Paste the URL into Flutterwave → Settings → Webhooks, make up a long random **Secret hash**, and enter the same value in PressPaywall. |

Events handled:
- **Stripe:** `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `invoice.paid` (renewals), `customer.subscription.deleted`, `charge.refunded`, `charge.dispute.created`.
- **PayPal:** Payment capture completed, Payment capture refunded, Payment capture reversed, Customer dispute created.
- **Paystack:** `charge.success`, `refund.processed`.
- **Flutterwave:** `charge.completed`. Each payment is double-checked with Flutterwave before it is applied. Flutterwave refunds are not sent by webhook, so remove access by hand from **Users** if you refund a Flutterwave payment.

A full refund or a chargeback on the reader's current subscription ends their access straight away. Partial refunds, and refunds of an older payment, are logged for review and leave access unchanged. Sites set up before per-gateway URLs existed can keep their Stripe webhook pointed at `/wp-json/presspaywall/v1/webhook`.

### 7.2 Stripe
- Enter your **Stripe Publishable Key**, **Secret Key**, and **Webhook Signing Secret**.
- Supports major credit and debit cards globally via Stripe Checkout.

### 7.3 PayPal
- Enter your **PayPal Client ID**, **PayPal Secret Key** and **Webhook ID**.
- Toggle between **Sandbox** (for testing) and **Live** modes.
- PayPal does not take Naira, so it is offered only to readers paying in US dollars.

### 7.4 Paystack & Flutterwave (African Payments)
- **Paystack:** Enter **Public Key** and **Secret Key**. Enables debit cards, bank transfers, USSD, and Apple Pay for NGN transactions.
- **Flutterwave:** Enter **Public Key**, **Secret Key** and **Webhook Secret Hash**. Handles multi-currency African collections and mobile money payments.

### 7.5 Dev/Testing Mock Gateway
- When API keys are left blank or mock mode is enabled, the system displays a testing banner allowing instant subscription activations for local staging and design reviews.

---

## 8. Discounts, Promo Codes & Audience Banners

Navigate to **PressPaywall → Discounts & Promotions**.

### 8.1 Coupon Code Builder
- Create coupon codes (e.g., `SAVE20`, `WELCOME50`).
- Choose **Percentage (%)** or **Fixed Amount ($/₦)** discount types.
- Set optional expiration dates and active/disabled statuses.
- Real-time AJAX validation applies discounts instantly on the frontend checkout screen.

### 8.2 Audience Targeted Banner Modals
Engage different reader segments with specialized promotional slide-ins:
- **Free Readers:** Promote trial upgrades and annual plan benefits.
- **About-to-Expire Subscribers:** Offer renewal incentives to prevent churn.
- **Expired Subscribers:** Display win-back discounts to reactivate lapsed accounts.
- View real-time impression counts, clicks, and conversion rates directly in the dashboard.

---

## 9. User Directory & One-Click CSV Exports

Navigate to **PressPaywall → User Manager** (`admin.php?page=presspaywall-users`).

### 9.1 Quick CSV Export Toolbar
Positioned directly above the User Directory table, click any badge for an instant, filtered CSV download:
- 📥 **Active Subscribers:** Complete list of all paid B2C subscribers and active B2B corporate accounts.
- 📥 **About to Expire:** Subscribers whose access ends within the next 3 days (ideal for custom email re-targeting).
- 📥 **Expired Subscribers:** All lapsed B2C readers and expired corporate accounts (ideal for win-back campaigns).
- 📥 **All Users:** Complete user directory export.

### 9.2 Custom Segment & Format Exporter
In the sidebar **Export Directory Users** box, choose from:
- **Segment Filters:** Active Subscribers, About to Expire, Expired, Active B2C Only, Active B2B Only, Metered Readers, or Registered Free Users.
- **Export Formats:**
  1. *Standard Export:* ID, Username, Email, Display Name, Full Name, Phone, Company, Role, Expiration.
  2. *Subscription Lifecycle:* ID, Username, Email, Subscription Status, Start Date, Expiration Date.
  3. *Full Migration Backup:* Includes cryptographically secure password hashes for zero-downtime server migrations.
- **Date Range Pickers:** Filter by registration dates using calendar inputs.

---

## 10. Admin Password Controls & User Management

Inside the **User Manager** table, administrators can manage credentials directly without navigating to default WordPress user screens:

### 10.1 Direct Password Override & Generator
1. In the user row under **Actions**, click **Reset Password**.
2. A secure modal appears displaying user details.
3. Click **Generate Strong Password** for a 16-character secure string (or enter a custom password).
4. Toggle the eye icon to view/hide the password.
5. Check **Force user to change password on next login** to require an immediate credential update upon sign-in.
6. Click **Update Password**.

### 10.2 Instant Reset Link Email Dispatch
- In the user row under **Actions**, click **Send Reset Link**.
- PressPaywall immediately generates a secure WordPress reset token and emails a branded HTML password reset email to the user with a single click.

---

## 11. Automated Messaging & Customizable Email Templates

Navigate to **PressPaywall → Settings → Email Notifications & Templates**.

All emails are delivered as responsive HTML templates styled with your publication branding.

### 11.1 Configurable Templates & Triggers

| Template | Trigger Event | Editable Fields | Available Placeholders |
|---|---|---|
| **12a. Welcome Email** | Immediate on account registration | Subject, Banner Title, HTML Body | `{username}`, `{email}`, `{free_limit}`, `{reset_period}`, `{site_title}`, `{site_url}` |
| **12b. Subscription Receipt** | Immediate on successful payment | Subject, Banner Title, HTML Body | `{username}`, `{email}`, `{invoice_id}`, `{gateway}`, `{amount}`, `{currency}`, `{interval}`, `{expire_date}`, `{site_title}`, `{site_url}` |
| **12c. Renewal Reminder** | Daily Cron at 30, 14, 7, 3, and 1 day before expiration | Subject, Banner Title, HTML Body | `{username}`, `{email}`, `{days}`, `{expire_date}`, `{renew_url}`, `{site_title}`, `{site_url}` |
| **12d. Subscription Expired** | Daily Cron when expiration date passes | Subject, Banner Title, HTML Body | `{username}`, `{email}`, `{expire_date}`, `{renew_url}`, `{site_title}`, `{site_url}` |
| **12e. Password Reset** | When requested by user or admin "Send Reset Link" | Subject, Banner Title, HTML Body | `{username}`, `{email}`, `{reset_url}`, `{site_title}`, `{site_url}` |

---

## 12. Reports, Reading Journeys & Conversion Funnels

Navigate to **PressPaywall → Reports & Funnels**.

- **Metered Conversion Funnel:** Visualizes traffic conversion across 4 key milestones:
  - *Stage 1 (Pageviews)* → *Stage 2 (Paywall Encounters)* → *Stage 3 (Free Registrations)* → *Stage 4 (Paid Subscriptions)* with stage drop-off percentages.
- **Top Read Articles Leaderboard:** Ranks most popular articles by total views and unique reader counts over custom date intervals.
- **Subscription Channels Revenue:** Breakdown of transactions and total revenue by gateway (Stripe, PayPal, Paystack, Flutterwave, B2B) and currency (USD, NGN).
- All reports feature dedicated **Export CSV** buttons with native date range selectors.

---

## 13. Frontend Shortcodes Reference

Embed these shortcodes on pages or templates to render custom subscriber flows:

| Shortcode | Purpose | Best Practices |
|---|---|---|
| `[presspaywall_login]` | Full-featured reader sign-in form with password visibility toggle and reset links | Use on `/login/`. Redirects logged-in users to `/profile/`. |
| `[presspaywall_signup]` | Registration form with B2C tier selector and B2B organizational inputs | Use on `/signup/`. Supports pre-filled email via `?invite_email=...`. |
| `[presspaywall_profile]` | Reader account portal (Subscription status, Article counter, Notification prefs, Invoices) | Use on `/profile/`. Requires user login. |
| `[presspaywall_pricing]` | Standalone pricing table with USD/NGN toggles and coupon promo inputs | Use on `/pricing/` or landing pages. |
| `[presspaywall_b2b]` | Self-service B2B Corporate Portal (Seat counters, invites, domain management) | Use on `/b2b-dashboard/`. Visible to B2B Admins. |

---

## 14. Security, Performance & Uninstallation

### 14.1 Security Architecture
- **CSRF Defense:** All admin actions, password modifications, exports, and frontend AJAX handlers verify WordPress nonces.
- **Data Sanitization:** Strict input cleaning via `sanitize_text_field`, `sanitize_email`, `sanitize_key`, and output escaping via `esc_html`, `esc_attr`, `esc_url`.
- **Capability Checks:** All administrative and export endpoints require the `manage_options` capability.

### 14.2 Clean Uninstallation
PressPaywall includes a comprehensive `uninstall.php` routine. If the plugin is deleted via the WordPress Admin panel:
- All custom tables (`*_presspaywall_article_reads`, `*_presspaywall_counters`) are cleanly dropped.
- All plugin settings and options (`presspaywall_settings`, `presspaywall_discounts`, etc.) are purged.
- The scheduled CRON hook (`presspaywall_daily_cron`) is cleared.
- User metadata keys prefixed with `_presspaywall_` are removed, leaving your database lightweight and clutter-free.

---

*Manual updated for PressPaywall v2.3.0 — Antigravity Engineering*
