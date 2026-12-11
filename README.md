# NoteLink

A simple web app for writing notes in Markdown and linking them together. You can use it for any kind of notes. Our client uses it for articles and system documentation. Instead of one long page, you write short notes, one for each topic, and link them from one main note. You can then share the whole set with one read-only link.

## Features

- **Markdown notes** with a live preview and automatic saving
- **Folders**: create, rename, delete (notes in a deleted folder move to "No folder")
- **Links between notes** with `[[Note Title]]`, plus backlinks
- **Tags** with `#tag`, and search
- **Trash** with restore, and confirmation before anything is deleted
- **Images**: upload, paste or drop (JPG, PNG, GIF, WebP)
- **Note graph** that shows how notes link together
- **Share by link**: a read-only link that works without an account
- **Share linked notes** (optional): readers can open the notes your main note links to, and go back
- **Welcome note** that works as a quick guide for new users
- Light and dark theme, and a layout that works on phones

## Built with

- HTML, CSS and plain JavaScript (no libraries)
- PHP (a single `api.php` file that replies in JSON)
- MySQL

## Files

| File | What it is |
|---|---|
| `index.html` | The whole web page (screens, editor, reader) |
| `api.php` | The server code |
| `config.php` | Your database settings (**do not upload this to GitHub**) |
| `schema.sql` | Creates the tables |
| `share_update.sql` | Adds sharing (run once) |
| `share_update_2.sql` | Adds sharing of linked notes (run once) |

## Setup

### 1. Create the database

1. Create an empty MySQL database (for example in phpMyAdmin).
2. Open the **SQL** tab and run these files **in this order**, once each:
   1. `schema.sql`
   2. `share_update.sql`
   3. `share_update_2.sql`

### 2. Add your settings

Create `config.php` next to `api.php`:

```php
<?php
define('DB_HOST', 'localhost');        // on InfinityFree: the host from your control panel
define('DB_NAME', 'your_database');
define('DB_USER', 'your_user');
define('DB_PASS', 'your_password');
```

### 3. Run it

**On your computer (XAMPP)**

1. Copy the files into `xampp/htdocs/notelink/`.
2. Start Apache and MySQL.
3. Open `http://localhost/notelink/`.

**On InfinityFree (or other hosting)**

1. Upload the files to the `htdocs` folder.
2. Use the database host, name and user from the hosting panel in `config.php` (the host is not `localhost`).
3. Turn on the free SSL certificate and open the site with `https://`.

Share links use the address you opened the site with. On `localhost`, other people cannot open them. Use your real domain for that.

## Example: a long article or document

1. Write a main note for your article or system. It works as a table of contents.
2. Write one short note for each topic.
3. Link each topic from the main note with `[[Topic Name]]`.
4. Open the main note and click **Share**. Tick **Also share notes linked from this note**.
5. Send the link. Readers click a topic, read it, and press **Back**.

Anyone who has the link can read the note. Click **Stop sharing** to turn it off. If you share again, you get a new link.

## Limits

- Password: 6 to 72 characters
- One note: up to 1 MB
- One image: up to 5 MB, and 50 MB of images per user
- One share link can open up to 50 linked notes

## Security notes

- Passwords are stored as hashes (`password_hash`), never as plain text.
- Every POST request needs a custom header, which blocks requests from other websites.
- Uploaded images are kept in a folder that blocks direct links. Only `api.php` serves them, and only to the owner or to readers of a shared note that uses them.
- Share codes are random 32-character strings.

## Troubleshooting

- **"The server sent an unexpected reply."** Check that `config.php` is uploaded, and open `api.php?action=me&i=1` in a browser. A working setup shows `{"user":null}`. Press F12 and look at the Console to see what the server sent.
- **"The database is out of date."** Run the SQL files from the setup section, in order.
- **Free hosting shows a browser check page.** The app already adds `?i=1` to its requests to skip it.

## Documents

The `docs` folder (if you add it) holds the project documents:

- SRS Portfolio (requirements, use cases, diagrams, traceability matrix)
- Architectural Design Document (components, deployment, scenarios, risks, ADR)

## Suggested `.gitignore`

```
config.php
uploads/
```

## License

[Choose a license, for example MIT]
