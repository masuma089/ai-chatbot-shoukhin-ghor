# Shoukhin Ghor: AI Chatbot (WordPress + OpenAI)

Lab project 7 of 9 · **Live:** https://shop.masumaflow.com

Built within a WordPress e-commerce website, "Shoukhin Ghor", an online shop for handmade home and garden decor, this project adds an AI chatbot named "Mati" through a custom plugin I wrote. The chatbot connects to the OpenAI API through a secure WordPress route, so the API key is never exposed to the browser, and it can be configured from its own settings page. To give context-aware answers, each question is sent together with store information, the product list, the product the customer is viewing, their cart and the recent conversation. Mati replies in Bangla or English, suggests products as cards with an "Add to cart" button, and offers quick-reply buttons, making shopping easier and more engaging.

## The chatbot plugin

`wp-content/plugins/shoukhin-ai-chat/` is my own plugin. It adds the "Mati" chat box, a REST route (`/wp-json/sgchat/v1/ask`) that calls the OpenAI Chat Completions API from the server, a settings page (Settings > AI Chatbot) for the API key and model, store and cart context for context-aware answers, product cards, and a fallback mode that answers from shop data when no API key is set. The API key is never sent to the browser.

## Built with

WordPress 7.1.5, on a local XAMPP server, now hosted at https://shop.masumaflow.com

**Theme**

- Astra 4.14.3

**Plugins**

- All-in-One WP Migration and Backup 7.114
- Cart Abandonment Recovery for WooCommerce 2.2.3
- CartFlows 3.3.4
- Elementor 4.4.2
- Modern Cart Starter for WooCommerce 1.1.2
- Power Coupons for WooCommerce 1.0.9
- Shoukhin AI Chat 1.0
- Starter Templates 4.7.13
- SureForms 2.14.3
- Ultimate Addons for Elementor (UAE) 2.9.8
- WooCommerce 11.3.1

## What is in this repo

The **complete WordPress site**: WordPress core, the theme, every plugin, all uploaded images and locally hosted fonts, and my own code (`wp-content/plugins/shoukhin-ai-chat/`, `wp-content/mu-plugins/`), plus `database/full-site.sql`.

For privacy, the database export has **no** admin password hash, login sessions, security keys, chatbot log, payment settings, orders or form submissions. `wp-config.php` is not included either (it holds database settings and secret keys); use the `wp-config-sample.php` that comes with WordPress.

## Run it locally (XAMPP)

1. Clone this repo into `C:\xampp\htdocs\7-AI-Chatbot`.
2. Create a MySQL database in phpMyAdmin and import `database/full-site.sql`.
3. Copy `wp-config-sample.php` to `wp-config.php` and fill in the database name, user and password. Add fresh keys from https://api.wordpress.org/secret-key/1.1/salt/
4. If you use a different folder or domain, run `wp search-replace 'http://localhost/7-AI-Chatbot' 'http://YOUR-SITE' --all-tables`.
5. Set an admin password: `wp user update admin --user_pass=NEW-PASSWORD`.
6. Go to Settings > Permalinks and click Save, then open the site.

## Screenshots

**Home**

![Home](screenshots/r7-home.jpg)

**Mati chatbot suggesting products**

![Mati chatbot suggesting products](screenshots/r7-chat.jpg)

**Shop**

![Shop](screenshots/7-shop.jpg)

---

Made by **Masuma Shikder** for the Web Engineering Lab (0613-228), Department of Multimedia and Creative Technology, Daffodil International University, Summer 2026.
