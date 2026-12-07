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

- `wp-content/uploads/`: images and logos used on the site (Unsplash photos), plus locally hosted fonts
- `wp-content/astra-local-fonts/`: Google Fonts downloaded by Astra so nothing loads from a CDN
- `wp-content/plugins/shoukhin-ai-chat`: my own code
- `wp-content/mu-plugins`: my own code
- `wp-content/shoukhin-minimal-style.css`: my own code
- `database/content.sql`: pages, Elementor layouts, menus, products and settings. It has **no** user accounts, passwords, API keys, orders, logs or form entries.

WordPress core and the third-party theme and plugins listed above are not included. Install them from wordpress.org (Pro Elements from its GitHub releases).

## Restore locally

1. Install WordPress and create an admin user.
2. Install and activate the theme and plugins listed above.
3. Copy this repo's `wp-content` folder over the site's `wp-content`.
4. Import `database/content.sql` with phpMyAdmin or `mysql`.
5. Run `wp search-replace 'http://localhost/7-AI-Chatbot' 'http://YOUR-SITE' --all-tables`, then `wp elementor flush-css`.

## Screenshots

**Home**

![Home](screenshots/r7-home.jpg)

**Mati chatbot suggesting products**

![Mati chatbot suggesting products](screenshots/r7-chat.jpg)

**Shop**

![Shop](screenshots/7-shop.jpg)

---

Made by **Masuma Shikder** for the Web Engineering Lab (0613-228), Department of Multimedia and Creative Technology, Daffodil International University, Summer 2026.
