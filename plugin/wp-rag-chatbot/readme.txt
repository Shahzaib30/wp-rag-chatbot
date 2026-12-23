=== WP RAG Chatbot ===
Tags: chatbot, ai, support, search, leads
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A chat assistant that answers visitors' questions from your published content.

== Description ==

WP RAG Chatbot adds a chat widget to your site. It answers from your own published pages, streams its replies and links to the pages it used. When the content does not hold an answer, it says so.

The plugin needs a chat service (the "backend") to work. You give it the backend's address and an API key; the person who runs the backend provides both. See "External services" below for what is sent there.

* Choose which public post types are indexed. Publishing, updating and withdrawing posts keeps the index current.
* The widget's color, position, greeting and "I don't know" answer are settings.
* Optionally asks visitors for their name and email address after a number of answers. These stay in your WordPress database and can be exported as CSV.
* Rate limits per visitor and per IP address.
* Works with WordPress's personal data export and erasure tools.

AI answers can be wrong. Keep that visible to your visitors.

== Installation ==

1. Upload the plugin's zip under Plugins, Add New Plugin, Upload Plugin, and activate it.
2. Open "WP RAG Chatbot" in the admin menu.
3. Paste in the backend address (it must start with https://) and the API key, then save.
4. Press "Test connection".
5. Choose the content to index and press "Index my site". Indexing continues in the background.
6. Turn on "Show the chat widget on the site" and save.

The operator of the backend has to list your site's address as an allowed origin, or the chat cannot reach the service.

== Frequently Asked Questions ==

= Where does my data go? =

To the backend you configured, and nowhere else. See "External services".

= Which cookies are set? =

One, named wprag_vid. It holds a random visitor id, lasts 30 days and is set only when a visitor opens the chat. It is used to limit requests and to tie a conversation to the browser that started it.

= How is the API key stored? =

A key saved in the settings is stored unencrypted in the options table of the database. To keep it out of the database, add it to wp-config.php instead:

    define( 'WPRAG_API_KEY', 'your key' );

The key is never put in a page or a response to a browser; the settings page shows only its last four characters.

= My server reaches the backend at a different address than browsers do =

For example inside one private network or Docker setup. Set the address for the server in wp-config.php; the address in the settings stays the one browsers use:

    define( 'WPRAG_INTERNAL_BACKEND_URL', 'https://backend.internal.example' );

= Can the backend address use http://? =

Only for localhost and 127.0.0.1. For local development with another host name, define this in wp-config.php. Do not use it on a public site: the key and visitors' questions would travel unencrypted.

    define( 'WPRAG_ALLOW_HTTP', true );

= What is indexed? =

Published posts and pages, without a password, of the post types you select, rendered as a logged-out visitor sees them. Text that is only hidden with CSS is still part of the page and is indexed, so do not rely on CSS to keep text private.

= How do I change or leave out a page? =

Use the wprag_document filter. Return null to leave the page out. You can change the title, url, type, language, modified and html values; the id and action are fixed.

    add_filter( 'wprag_document', function ( $document, $post ) {
        if ( 'private-offer' === $post->post_name ) {
            return null;
        }
        $document['title'] = 'Help: ' . $document['title'];
        return $document;
    }, 10, 2 );

A change takes effect when a page is sent again: save it, or press "Index my site".

= How do I hide the chat on some pages? =

    add_filter( 'wprag_show_widget', function ( $show ) {
        return is_page( 'checkout' ) ? false : $show;
    } );

= My site is behind a proxy or CDN =

Enter the proxy's IP addresses or CIDR ranges under "Trusted proxies". Without that, every visitor appears to come from the proxy, and all of them share one IP address's rate limits (by default 30 messages a minute and 300 a day).

The limits count IPv6 visitors per /64 network, since one connection usually owns a whole /64.

= When does a message count against the monthly allowance? =

As soon as the backend accepts it, also when the visitor then presses Stop or closes the page.

= The chat does not work on www (or without it) =

Serve the site from one address only, either with or without www, and redirect the other. The session cookie and the backend's allowed origins are tied to the exact address.

= Every message fails =

Check that the server's clock is correct. The signed pass for a message lasts one minute, and a clock that is more than 30 seconds fast has every pass refused.

= Indexing does not progress =

Indexing runs on WP-Cron while the settings page is closed. If WP-Cron is disabled, make sure a real cron job calls wp-cron.php. A page that cannot be rendered is retried several times before it is listed as failed, and a full run does not finish until then.

= Which visitor details are stored in WordPress? =

The name and email address a visitor enters in the lead form, with the page, the conversation id, a visitor id, the time and the consent text they agreed to. They are not sent to the backend. Set "Answers before the lead form" to 0 to switch the form off. For rate limiting, IP addresses are kept in hashed form for up to two days.

= What happens when I delete the plugin? =

Your data is kept unless you turned on deletion on uninstall in the settings. With it on, the leads, settings and tables are removed, and the backend is asked to delete its copy for the API key. Sites that share one API key (for example a network using WPRAG_API_KEY, or a copied staging site) share that data, so deleting it from one deletes it for all. Conversation erasures still waiting to be sent are lost if the backend cannot be reached at that moment; the backend's retention period then applies.

= How are updates delivered to the private build? =

Define the address of an update manifest in wp-config.php. It must be a public https:// address:

    define( 'WPRAG_UPDATE_URL', 'https://updates.example.com/wp-rag-chatbot.json' );

The manifest is JSON with version, download_url (https, on the same host as the manifest), requires, requires_php, tested and changelog. It is checked at most every 12 hours.

== External services ==

This plugin connects to one external service: the chat service (backend) at the address you enter in its settings. It indexes your content and writes the answers. It is used under the terms and privacy policy of whoever operates that backend; ask them for both. Nothing is sent until you enter an address and a key.

What is sent:

* From your server: the content of published posts of the selected post types (id, title, address, post type, language, modification date and rendered HTML), when you index the site and when such a post changes; which posts still exist; your "I don't know" answer and the site's language, when you save the settings; the API key, with each request.
* From your server, for privacy tools: a conversation id, to fetch or delete that conversation; and a request to delete the site's data when the plugin is deleted with that option on.
* From a visitor's browser, directly, when they send a question: the question and a short-lived signed pass holding a random visitor id and a conversation id. As with any direct request, the service also receives the browser's IP address and your site's origin.

Names and email addresses from the lead form are never sent. The plugin sends nothing to anyone else. The one exception is optional: with WPRAG_UPDATE_URL defined, your server requests the update manifest and package from that address.

== Changelog ==

= 0.1.0 =
* First release.
