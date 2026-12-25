# Comments for other websites

A blog, a news site or a manual can show comments from the board below its pages. Each
page gets a thread; the page shows the thread's replies, and its readers write theirs on
the board, with their account there. This guide is for the board's administrators and for
whoever looks after the website.

## Setting it up

1. **On the board**, under **Administration → Comments for websites → Add a website**,
   enter the website's addresses (such as `https://blog.example`), the forum its threads
   belong in and the member who starts them. Only members of the Administrators group can
   do this. The member needs the right to start threads in that forum.
2. **On the website**, put this line into the template of its articles, where the comments
   belong. The page of the website on the board has it ready to copy:

   ```html
   <script src="https://forum.example/embed/comments.js" async></script>
   ```

3. **Check a page.** The same page opens an address as the board does before it starts a
   thread, and says what it finds.

If a page got no thread, the list of websites says why and for which page.

## What the code can be told

| Attribute | Effect |
|---|---|
| `data-url="…"` | The page's address. Otherwise the page's `rel="canonical"` link counts, or else the address bar. |
| `data-theme="dark"` | Always dark, or always light with `light`. Otherwise the comments follow the background they stand on. |
| `data-language="de"` | The language of the buttons and dates. Otherwise the reader's, if the board has it. |
| `data-button="Show comments"` | Loads nothing from the board until the reader presses a button with this text. The button has the website's own look. |
| `data-title="Kommentare"` | What screen readers call the frame. Otherwise "Comments". |

**Without the script**, a link does as well. It leads to the page's thread, or to a page
where the first comment can be written:

```html
<a href="https://forum.example/comments?url=https://blog.example/my-article">Comments</a>
```

Readers whose browser runs no JavaScript see nothing of the script. The same link within
`<noscript>…</noscript>`, right behind it, leads them to the comments too.

**A website with a Content Security Policy** has to allow the board:
`script-src https://forum.example; frame-src https://forum.example`.

## Pages and their threads

- **The thread starts** when a reader wants to write the first comment, or with the first
  visit to the page if the website is set up that way. The board then opens the page itself
  and takes its title and description. The first message is that description with a link to
  the page.
- **The page must show the comments:** its HTML has to hold the code above, the board's
  frame or a link like the one above. This way nobody can fill a forum with threads about
  pages that never asked for them.
- **The board must be able to open the page:** without signing in, at the usual ports
  (80 and 443), and not in a private network. A website that is still being built at home
  can show the comments of a page that has a thread, but gets no new ones.
- **One page, one thread.** A place on the page (`#…`) and what newsletters and social
  networks add to addresses (`utm_source` and the like) make no other page of it. Nor do
  `http` instead of `https` or a slash at the end, so a website that moves to https keeps
  its comments once both addresses are entered.
- **A page that moves** keeps its thread with `data-url` set to its old address.
- **On the board** the thread is like any other: it can be moved, renamed, closed, merged
  (its pages follow it) and deleted. Its header links to the page. A page whose thread was
  deleted for good can get a new one.

## What readers see

- The latest 30 replies, the oldest of them first, with a link to the earlier ones.
- What a guest sees on the board, whoever they are. If guests may not read the forum, the
  page says that only members can read the comments, with a link to the board.
- Times in the time zone of their own browser.
- Links lead to the board in the same tab. Readers without an account can write first and
  sign up then, if the board allows it (**Settings → Registration**).

## Privacy and security

- **Readers' browsers contact the board** when the comments load, so its server learns
  their IP address, as with anything a page loads from elsewhere. Neither the script nor
  the frame sets cookies or stores anything in the browser. With `data-button`, nothing is
  loaded before the reader asks for it. Whether the website's privacy policy has to mention
  this is for its operator to say.
- **Only the addresses entered** can show the comments, and only the comments of their own
  pages (`frame-ancestors`). Every other page of the board refuses to stand in a frame.
- **Nothing in the frame acts for a reader.** It ignores sign-ins; replying, reacting and
  everything else happens on the board.
- **Limits:** one network can have 20 threads started in an hour, one website 200.

## Moving from Discourse or Vanilla

The importers for [Discourse](IMPORT.md#what-is-carried-over-from-discourse) and
[Vanilla](IMPORT.md#what-is-carried-over-from-vanilla) bring over the websites that showed
comments and which topic belongs to which page. Put the board's code in place of the old
forum's, and the comments are back.
