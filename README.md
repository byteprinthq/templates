# Templates

Save a finished game server in Pterodactyl as a template, with its settings, plugins and start, and make new servers from it.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The page Templates of a server](art/page.webp)

    blx install https://github.com/bloxent/templates

## What you get

- **A template of your own server in one card.** Files by kind and folder with their sizes, start settings, variables and planned tasks. You see what goes in and
  what stays out before anything is made. The server itself is not changed.
- **Passwords and keys stay out.** Values that look like a password, key or token are found in settings files and start settings and are taken out. Each is asked for
  again, drawn anew or left empty, as you say. Ports, the name of the server and the message of the day are places to fill in, too. The value of a start variable you may not see goes into no file of a template.
- **Put it on another server.** With a preview of new and replaced files and of every changed start setting. What is replaced is kept in the server, and one press brings it back.
- **New servers from it.** An administrator makes up to 50 at one press, each with its own owner, node, port, passwords and values.
- **Versions.** A template can be made again from its server. The versions before it stay until you delete them.
- **Share it.** With people you choose, or, as an administrator, with everybody on the panel, with a picture and words in seven languages.
- **From panel to panel.** One file to export and import. It is checked before you can keep it, and you read what is in it first.
- **You decide what people may do.** Making, sharing, exporting and importing can each be switched off. Space, number and size have limits.

## Every feature in pictures

### Choose the files

![The card for a template, step Files: kinds with their number and size, and the folders below](art/files.webp)

Worlds, players' data, logs and databases stay out unless you take them. Keys, links and the folders of other extensions never go in.

### Decide about the secrets

![The step Secrets: each place with a password, and what a new server gets there](art/secrets.webp)

You see the file and the line, not the value.

### See everything before it is made

![The summary: what goes in and what stays out](art/overview.webp)

### Put a template on a server

![The preview of a template on another server](art/put.webp)

The server stops only when everything is ready, and starts again afterwards.

### Take it back

![The page of the server with the template that was put on, and the button to take it back](art/back.webp)

### Your templates

![The list of your own templates in your account](art/mine.webp)

### What is in a template

![One template: what it was made of, its ports, and what can run](art/one.webp)

### Bring a template from another panel

![A file that was checked, with everything that is in it](art/bring.webp)

### The collection for administrators

![All templates of the panel with their owner and size](art/collection.webp)

### Make many servers

![The card for new servers, step Values](art/new.webp)

### Watch them being made

![New servers with their progress and address](art/jobs.webp)

### Settings

![What people may do, how much, and where templates are stored](art/settings.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The page Templates of a server in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="Templates on a phone">

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/templates/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/templates

The panel's scheduler (cron) and its queue have to run, as Pterodactyl asks for anyway.

Languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the word in its menu from the package, so that one stays
English unless the extension [Languages](https://github.com/bloxent/languages) is installed.

## What goes in, and what does not

| | |
|---|---|
| Goes in, unless you leave it out | settings, plugins and mods, the program of the server, other files, start settings, planned tasks |
| Stays out, unless you take it | worlds, players' data, database files, logs, archives and backups, files the server makes again |
| Never goes in | keys and saved logins, `eula.txt`, links, folders of other extensions, `node_modules` and its like, the content of the panel's databases |

A template remembers how many databases it needs. A new server gets empty ones, and their access is written into its files.

Finding secrets is work by names and shapes: `rcon.password`, `token`, `apiKey`, addresses with a login in them, private keys and so on, in text files up to 2 MB. A file that
cannot be read as text and holds a value that was found elsewhere stays out. **A password in an unusual place under a harmless name is not found.** Plugins and programs keep data in their own ways. Look at the files of a template
before you share it.

## Rights

| Right at a server | What it allows |
|---|---|
| `ext.templates.view` | Open the page and see what is going on |
| `ext.templates.make` | Make a template of this server. Also needs the right to read files |
| `ext.templates.put` | Put a template on it and take it back. Also needs the rights to create, change and delete files |

Start settings, planned tasks, databases, and stopping and starting ask for the panel's own rights as well; without them that part is left out, and the card says so. A planned task that types a command, starts or stops the server or makes a backup also needs that right, as when you make it by hand.

Taking a template back gives nobody more than they have. If it would change a locked start variable or the Docker image and you may not change them,
nothing is taken back and the page says who can. What somebody changed afterwards and you may not change stays, and the page says so. The rights
are checked again when the work begins and at every step. New servers and the collection are for administrators at the panel, not for API keys.

A template belongs to the person who made it, not to the server: whoever may make one takes the files with them.

## Where templates are stored

In a folder of the panel (`var/templates` in the official image), in a folder you choose, or in a bucket that speaks S3. Put the folder into the backup of your panel.
At first each person has 2 GB for 20 templates, one template can have 1 GB and 20,000 files, and the way back stays 7 days. You can change all of it.

## A file from another panel

It is refused if a name in it leads elsewhere, if it holds links or devices, the same name twice, something its own list does not name, or far more than it says; also if a part was
changed. Nothing in it runs while it is checked. Its start command is only used if an administrator says so. If your panel has no egg that is surely the same, you choose the games it fits.

A template can hold plugins and programs of other people. With the extension [Node](https://github.com/bloxent/node) its program looks for harmful files before a template
is put on a server. Without it nobody looks, and the page says so.

## With other extensions

- [Node](https://github.com/bloxent/node): looks for harmful files, and knows the size of folders that stay out. Everything else works without it.
- [Plans](https://github.com/bloxent/plans): decide by game and egg whether Templates is there, and whether templates may be made or put on.

While Switch Game, Saves, Versions, Worlds, Importer, Market, a Rust wipe or Backups Plus is at work on a server, or the panel makes a backup of it,
no template is put on or taken back there. Uploads in Files and restores from Trash are not announced to anybody: each file then is wholly
the one or the other.

## What leaves your panel

Nothing, unless you choose an S3 storage: then the files of templates go there.

## Remove it

    blx remove templates

Servers made from templates stay as they are. The templates, their files and the tables (`tplx_...`) are deleted. Old files that were kept for taking a template back stay in the
servers, in the folder `.templates`. Remove the extension while it is switched on: a switched off extension is not told that it is being removed, so its tables and files stay.

## Tests

`bash tests/run.sh` starts a small panel of its own with Docker, with a pretended machine that has real files, and takes it down afterwards. It hides secrets in many forms and looks
for them in every byte of a template, breaks the work off at every request, asks every address as every kind of person, and brings forged files.

## Tried

On real servers with Pterodactyl 2.0.0 and Wings 1.13.6:

- Templates of a Paper server with a plugin, a Node.js bot, a bot with a database, and a Mumble server.
- Nine new servers from templates at one press.
- A template file of 53 MB brought into a second panel.
- A template put on a server and taken back with the buttons of the page, in English and in Arabic (with a small test game).
- The extension Plans closing Templates for a server: no menu entry, no page, and the addresses refuse.

The rest was tried in the panel of the tests, with a pretended machine.

## Limits

- It does not copy the content of the panel's databases, and no backups.
- A file over 2 MB is packed without its text being looked through for new secrets; values that were found elsewhere are looked for in it.
- A template of a newer version of a game may not start on an older one. The page says so when both versions are known, which is mostly Minecraft.
- If the egg protects files from being changed, they stay as they are, and the page says how many.
- `eula.txt` of Minecraft never goes into a template: whoever runs a new server agrees to Mojang's EULA themselves, and the panel asks at the first start.
- Up to 50 servers at one press. A secret you type has to be another one for each of them; the same one twice is refused.
- Not tried: servers of 5 GB (one template holds 1 GB unless you raise it), storage at a real S3 provider, panels with several nodes, the program of the extension Node, and games other than those named under Tried.

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
