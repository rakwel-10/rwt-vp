# RWT-iDecide

A branching decision funnel. It walks a visitor through a sequence of screens,
records which way they went at every fork, and hands the whole record to a CRM
when they submit a form.

The engine is generic. The funnel loaded here is the Radiant Wave Lounge,
Richmond — 30 slides across six zones, five-way sort, four branch tracks.

---

## Run it

Double-click `index.html`. That is all — it runs straight from a `file://` URL
with no server, because the funnel is a `.js` file the page loads with a script
tag rather than JSON it has to fetch.

Add `?debug=1` to the URL to see slide IDs, production build notes, and the
payload a submission would send.

**One thing needs a server:** posting to the GoHighLevel webhook. A `file://`
page sends `Origin: null`, which most webhook endpoints reject on the CORS
preflight. Everything else — the whole funnel, every branch, the tags, the
payload assembly — works fine from a file. So use `file://` for review and
demos, and put it on a real host before it takes live leads.

To run it over http anyway, double-click `serve.cmd` (needs Node) or use Live
Server in VS Code. The bundled server speaks byte ranges, so video seeks and
streams properly rather than downloading whole before it will play.

---

## Layout

```
index.html              the shell, nothing else
config.js               webhook URL, identity gate, debug flags
assets/css/idecide.css  the whole design system
assets/js/blocks.js     block renderers — the content vocabulary
assets/js/engine.js     state, routing, layouts, validation, handoff
assets/js/music.js      the background music player
data/funnel.js          the funnel itself: every slide, every fork
assets/media/           the footage
serve.cmd / serve.js    optional local server
tools/                  six checks you can run in a browser
```

`tools/smoke.html` walks a whole path — identity, sort, focus tags, offer
selection, form validation, handoff — and prints pass/fail plus the exact
payload. Works from `file://`.

`tools/overflow.html` loads every slide at phone and tablet width and reports
any that scroll sideways. This one **needs the server** — browsers block iframe
access on `file://`, and the tool says so rather than reporting a false pass.
Trust it over a phone-sized screenshot: headless browsers on Windows enforce a
minimum window width and then crop the image, which fakes a clipped layout.

`tools/film.html` checks the film sequence: the title card, the countdown
ticking three-two-one, the dissolve, the right file on the right slide, the
button held back and then landing dead centre on the frame, and the sign-in's
background film being muted, looping and dropped again elsewhere. It drives
the end of the film directly rather than sitting through it.

`tools/media.html` is the one that checks the footage itself, and it runs in
**real time** — open it in a browser rather than driving it headless. It loads
every file the funnel names and reports whether each one decodes and how
quickly a first frame appears. Under 100ms means `faststart` is set and the
browser can begin playing before the download finishes; several seconds means
the `moov` atom is at the end of the file and the whole thing has to arrive
first. Fix that losslessly with
`ffmpeg -i in.mp4 -c copy -movflags +faststart out.mp4`.

`tools/interaction.html` checks the things that make it feel responsive and
the things that make the layout wide: that buttons really sit side by side,
that the two columns are beside each other, arrow-key movement, number-key
selection, that typing a digit into a form field does not navigate, the commit
animation, the back control, warm shadows, and that the drifting light paints
on both surfaces — two-directional on the dark screens, one copper bloom low
and right on the light ones — and stands down behind real footage.

`tools/music.html` checks the background player: that it starts on track one
at the level the funnel asked for, that next and previous walk and wrap, that
a finished track rolls into the next, that the volume slider moves the level,
that a film ducks it and the level comes back, and — the one that matters
most — that the same player survives five slide changes without being rebuilt
or restarted.

`tools/autoplay.html` checks the one claim that is easy to make and hard to
keep: that the music genuinely starts at page load. It runs under the
browser's real autoplay policy and takes a trusted click from outside the
page, because a click the page makes itself would be waved through where a
visitor's would not.

**Three of these need a server.** `media.html` times how soon a film is
playable, which needs Range requests; `overflow.html` reads inside iframes,
which browsers forbid between `file://` origins; `autoplay.html` needs that
outside click. Run them with:

```
node tools/run.js tools/media.html
node tools/run.js tools/overflow.html
node tools/run.js --strict tools/autoplay.html
```

`--strict` leaves the autoplay policy alone. Without it Chrome is told to
allow autoplay — right for the film tests, and the one thing that would make
the autoplay test lie. The rest open straight in a browser.

None of them are part of the funnel; delete the folder before you deploy if
you'd rather not ship them.

To start a new client: copy the folder, replace `data/funnel.js`, and change
the `theme` block inside it. Nothing else needs to move.

---

## Connecting GoHighLevel

Open `config.js` and paste the inbound-webhook URL:

```js
handoff: {
  webhookUrl: 'https://services.leadconnectorhq.com/hooks/XXXX/webhook-trigger/YYYY'
}
```

Until that is set, every submission is printed to the browser console and shown
in a drawer at the bottom of the screen, so you can see exactly what will be
sent before you wire it up.

### What arrives

```json
{
  "funnel": "radiant-wave-lounge",
  "identity": { "firstName": "...", "lastName": "...", "email": "...", "mobile": "..." },
  "tags": ["OWNER", "FOCUS_MENTAL"],
  "offer": { "id": "pack-3", "name": "Three-hour pack", "price": 157 },
  "fields": { "system": "Elite 2", "paymentPath": "Paid in full", "consent": true },
  "path": ["welcome", "S1", "S2", "S3", "S4", "S4b", "S9", "S14"],
  "choices": [{ "slide": "S3", "label": "...", "tag": "OWNER", "at": "..." }],
  "notes": [{ "kind": "opened", "detail": "$397 a month is a lot of money." }],
  "entry": { "referrer": "...", "utm": { "source": "..." } },
  "durationSeconds": 214
}
```

`path` and `choices` are the part a slide deck cannot give you. They tell the
booking desk how to open the call: which lane the person sorted into, which
focus categories they tapped, which objection panel they opened.

Map `tags` to GHL contact tags. Everything else is custom fields or a note.

### Timing

Nothing leaves the browser until a form is submitted, or until a button
sends the visitor to a GoHighLevel page (below).

### GoHighLevel checkout and calendar pages

Buying and booking happen on GHL, not in the funnel. `config.js -> ghl` holds
every link in one place:

| Link | Used by |
|---|---|
| `checkout['hour-1']`, `['pack-3']`, `['pack-10']` | Hour packs: S9, plus the fixed buttons on S5b and S5c |
| `checkout['vita-recharge']`, `['vita-restore']`, `['vita-radiate']` | Memberships: S10 |
| `call` | Home systems (S11a/b/c), "Book a call" on S12, "Talk to someone first" |

A choice opts in with `"link"`: `"offer"` (whichever rung the price ladder
has selected), `"call"`, or a fixed offer id such as `"pack-3"`. On click the
engine:

1. sends the lead to the webhook first (`capturedAt: "redirect"`, plus
   `redirectTo`), so the path, tags and product reach GHL even if the checkout
   is abandoned;
2. appends `first_name`, `last_name`, `email` and `phone` (whatever is known)
   and any `utm_*` parameters, so GHL forms and calendars open pre-filled. Turn
   that off with `prefill: false`;
3. opens the page in the same tab, so the browser's Back button returns the
   visitor to the slide they left.

**All seven GHL links are live** (December 2026): the six checkouts on
`access.radiantwavelounge.com` and the "Sales Call" calendar for every
"Book a call". `ghl-placeholder.html` is kept as a stand-in (`?for=pack-3`,
`?for=call`, …) to point a link at while its GHL page is being rebuilt. It
names the GHL page that belongs there, shows the product, price and the
details GHL would receive pre-filled, and has a button back to the slide the
visitor left.

**Where the pre-fill comes from.** The welcome form is a GHL embed, so the
funnel never sees its fields. GHL's `form_embed.js` saves the submitted
contact in this page's `localStorage` under `_ud`; the engine reads that back
(`identityFromGhl` in `assets/js/engine.js`) on registration and again just
before leaving for GHL.

**A blank link is safe.** The button falls back to its `"to"`, which is the
on-page form it always had (S14 for Lounge purchases, S16 for calls). Fill the
links in one at a time as each GHL page goes live. Buttons that leave the site
show a small ↗ only once their link is set.

S15 (pay in full / reserve with half) and S17 (online system order) are
`parked`: home systems now go to a sales call. With `?debug=1` a GHL button
stops short and shows the payload and the destination URL instead of leaving.
`tools/ghl.html` tests all of this with dummy links.

The welcome screen is a hard gate: name and email required, no way past it.
Every visitor is therefore named from the first screen, and every tag and fork
after that attaches to a real person. The cost is whatever share of traffic
will not give an email before seeing anything — worth watching once it is live.

To open the gate, edit the welcome slide's form in `data/funnel.js`: drop the
two `"required": true` flags and add
`"skip": { "label": "Look around first", "to": "S1" }`. The engine then tracks
skippers anonymously and back-fills their whole path onto the record the moment
they submit anything later.

---

## Editing the funnel

`data/funnel.js` is the only file you need to touch for copy and routing. It is
a plain JSON object with `window.FUNNEL =` in front of it, so edit it exactly
as you would edit JSON. Being a `.js` file, it also tolerates `//` comments and
trailing commas, which strict JSON forbids.

### A slide

```json
"S4": {
  "name": "Owner",              // internal label, never shown to the visitor
  "zone": "Branch",             // organisational only
  "tone": "room",               // optional — a dark panel on the cream page
  "surface": "dark",            // optional — the whole page goes dark
  "layout": "cinema",           // optional — "editorial" (default), "cinema" (full-bleed film), "hero" (sign-in)
  "wide": true,                 // optional — wider measure, for tables
  "display": true,              // optional — banner-size headline and copper rule (S3, S4, S9, S10, S13, S13r)
  "layout": "banner",           // optional — one centred column (S10's membership cards)
  "split": "third",             // optional — heading column a third wide, body two thirds (S9)
  "kicker": false,              // optional — every heading line full size, no small first line
  "eyebrowMark": "check",       // optional — a circled check before the eyebrow (S13r)
  "requires": "S13",            // optional — only shows once that slide's form was delivered this tab
  "footer": "7110 Forest Road…",// optional — a closing line under everything
  "parked": true,               // optional — written but not wired up yet
  "note": "production note, only visible with ?debug=1",
  "eyebrow": "line one\nline two",   // on a film slide this is the title card
  "countdown": 3,               // optional, film slides — 3, 2, 1 before the dissolve
  "background": { "video": "assets/media/x.mp4" },   // optional — film behind the page
  "background": { "image": "assets/media/x.jpg" },   //   …or a still, same layer
  "heading": "...",
  "blocks": [ ... ],
  "choices": [ ... ]
}
```

### A choice

```json
{
  "label": "See the three residential systems",
  "note": "$26,999",                     // optional second line
  "to": "S11",                           // omit for a terminal choice
  "weight": "primary",                   // primary | secondary (default) | outline | link | quiet
  "tag": "OWNER",                        // added to the record
  "set": { "system": "Elite 2" },       // recorded as a field
  "handoff": false,                      // terminal only: do not send a payload
  "endHeading": "All set.",              // terminal only
  "endText": "..."
}
```

Weight is visible on the page. `primary` is a filled copper plate,
`secondary` is a raised paper one, `quiet` is an exit on its own centred
line with no button at all. Both `primary` and `secondary` set the label
left and close with a small arrow circle, since they go somewhere; a
terminal choice (no `"to"`) gets no arrow. A sorting slide like S3 should
use no primary — you are sorting, not steering.

A label or note may name what the visitor already chose. `"Start {offer}"`
renders as "Start Vita Restore", and re-renders the moment they pick a
different tier. Available tokens: `{offer}`, `{offerPrice}`, `{system}`,
`{firstName}`. Each falls back to a neutral word when nothing is set yet.

Any heading, prose or choice label may also carry two markers:
`**ink bold**` for plain emphasis, and `_one copper accent_` for the single
color the page uses to point at a word — italic in a heading, bold wherever
it sits in a sentence. A heading that starts with a short line and a `\n`
gets that first line set smaller, as a kicker above the one it introduces —
that's how S3 reads "Before we go further," above the question itself.
Both markers are stripped back to plain words before anything is recorded
or sent to the CRM.

### Block types

| Type | What it is |
|---|---|
| `prose` | Paragraphs. `"lede": true` for the opening line. `"style"`: `title` (a heading in the column), `benefit`, `fact`, `center`, `terms`. Any block can take `"side": "head"` to sit under the heading in the left column. |
| `spec` | One line of hardware facts under a heading. |
| `aside` | The bridge box — volunteered information that costs the seller something. |
| `video` | Starts itself, with no title, duration or production chrome on screen. `"full": true` fills the screen; `"hold": true` keeps the slide's choices hidden until it finishes; `advanceTo` skips straight on instead. |
| `plan` | The room drawn to its actual configuration. `"screens": 16`. |
| `plates` | Big images. One fills the column, two sit side by side, three put the lead on top. Named slots until the photography lands. |
| `tiles` | The focus menu. Square cards with checkboxes, deliberately unlike the choice plates. Every tick is tagged `FOCUS_<NAME>`. |
| `panels` | Accordion. Mechanism and objections — always behind a click. |
| `ladder` | Price options. Selecting one records the offer. Give recurring items `"period": "a month"` so the number never reads as one-off. |
| `price` | One headline price with its strike-through. |
| `summary` | What the visitor has picked, shown above a capture form so nobody submits wondering what they agreed to. |
| `counter` | Real scarcity. Edit by hand, weekly. Never reset it. |
| `compare` | A table. Put the slide on `"wide": true`. |
| `form` | `role: "identity"` names the visitor; `role: "capture"` sends the payload. `title`, `intro` and `footnote` turn it into a labelled sign-in panel; `"panel": true` gives the ivory reservation panel. `"requireDelivery": true` refuses to confirm unless the webhook accepted the submission (preview with `?debug=1`). `"done": { "slide": "S13r" }` moves to a confirmation slide instead of confirming in place. |
| `offers` | Products side by side, each with its own button to its page in `config.js -> ghl.checkout`. `"variant": "cards"` (memberships, S10) or `"columns"` (open passes with fine dividers, S9). Rows line up across columns. |
| `memberNote` | The membership worth knowing about beside the passes: saving, benchmark, full-use qualifier and terms kept together, plus one action button. |
| `explore` | A panel with a heading, informational rows (not buttons) and one action — S13r's "Explore all options". |
| `ghlForm` | A GoHighLevel-hosted form embedded as an iframe (`src`, `scriptSrc`, `formId`, `formName`, `height`). The lead is captured by GHL the instant it's submitted, independent of this funnel. Advances to `then` when the iframe posts what looks like a submit event — see the comment above `ghlForm` in `assets/js/blocks.js` for the caveat on that detection. Submitting sets `idecide:registered` in localStorage; until it is set, any slide past the welcome sends the visitor back to it (`REGISTRATION GATE` in `assets/js/engine.js`). Clear that key to test the gate again. |

Full parameter lists are in the comment above each renderer in
`assets/js/blocks.js`.

### The validator

Every load checks the funnel and reports in the console: choices pointing at
slides that do not exist, dead ends, and unreachable slides. Slides marked
`"parked": true` are skipped.

---

## Things that need real values

| Where | What |
|---|---|
| `S6b` | `remaining: 11` — update weekly with the real count. Never reset it. |
| `S11`, `S11a-c` | System prices and the MSRP/introductory comparison — confirm they are current. The expired "Ends 31 October 2026" line was removed (November 2026). |
| `S13` | Shows "Request received" only once the webhook in `config.js` accepts the submission. Until that URL is set, visitors see "could not be sent". |
| Music weight | `bgm/2.mp3` is 2h 17m and 89MB. It streams, so a visitor only downloads what they hear, but it is a third of the repository on its own. Worth trimming. |
| Photography | The stills are borrowed from RhemaWave. Replace them with Richmond photographs when you have them: same `{ "src", "note" }` shape. |
| `S8b` | Testimonials, parked until written releases are signed. |
| `config.js` | The GHL webhook URL. |
| Welcome screen `ghlForm` | Submit a real test entry once live and check the browser console for the `[iDecide] message from GHL form` log — confirm it actually matches the `isSubmit` check in `ghlForm` (`assets/js/blocks.js`) before relying on it, since GHL's postMessage shape on submit isn't documented. |

---

## Design

Cream and copper, with copper's own patina as the second accent. Source Serif 4
carries all the editorial voice including body prose; Karla handles only the
interface.

The ground is a field rather than a flat fill: warm high-left, sinking to the
far corner, with a grain overlay at 3.5% so it reads as a material. Every
shadow is tinted warm brown (`#3A200C` at low alpha) — there is no grey
anywhere in the build, because grey on cream reads as dirt.

The page is daylight and the room is dark, and the dark appears only where the
room itself does. It arrives two ways. `"surface": "dark"` takes the whole page
— shell and ground — and is used for the welcome screen and the three film
slides, so the opening runs as one continuous dark stretch before the page
comes up into daylight at the sort. `"tone": "room"` puts a single dark panel
on the cream page, and only S5 uses it now.

There is no chrome. No step counter, no progress bar, no breadcrumb: the
visitor is never shown where they are in the funnel or how much is left, so
each screen reads as the only thing in front of them. The single exception is
a ghost back control in the top-left, at 28% opacity until you go near it.

### Two columns, not one stack

Every slide but the film and the sign-in uses the same editorial frame: the
heading holds the left column and sticks there while you read; everything the
visitor reads or touches runs down the right. A single centred column leaves
two thirds of a desktop screen empty, which was the old layout's real problem.

It collapses to one column below 1000px.

**How wide it goes.** The frame runs to 86rem, and to 96rem past 1700px, so a
large screen is used rather than framed with 180px of nothing down each side.
The heading column grows with it — `clamp(17rem,24vw,27rem)` rather than a
fixed 20rem — because a fixed column looks starved as the page widens around
it.

Width on its own would ruin the text, so the reading measure is capped
separately at 44rem and does not follow the frame. Prose stops where it stops;
the actions underneath take the full width. That gap on the right of a
paragraph is deliberate.

**The type is fluid, but only upward.** The base is
`clamp(17px,0.6vw + 12px,20px)`, which resolves to exactly the old 17px below
about 830px and climbs to 20px on a desktop. Phones get nothing new, so none
of the narrow layouts had to move. Headings and choice plates carry their own
clamps for the same reason — they are set in `rem`, which is the root size,
and would not otherwise have followed.

Three actions sit three across only where three fit. Between 1000px and
1180px they fall to two and wrap, because a third of a narrow column turns a
short label into three lines of text.

### The buttons

They sit in a row, not a stack — a grid that fits two, three or four across
depending on how many there are and how long the labels run. Full sentences
get two across at most; short labels get more. Below 720px they stack, because
that is genuinely the only thing that fits.

An exit ("I'm just looking around", "Show me the hour packs instead") is not a button.
It gets its own line, centred, with no plate at all, so it never competes with
the real action.

Choice plates are a rounded rectangle, text left, with a small arrow circle
closing the right edge — nothing else in the build is that shape. That matters
on the focus menu, where six selectable cards sit directly above three
navigation buttons: the square card with a checkbox is something you tick, the
plate with the arrow is somewhere you go. They were previously the same
control drawn twice, which is what made that screen confusing. A terminal
choice (no `"to"`) gets no arrow — there is nowhere for it to point.

Each plate carries a soft top-to-bottom gradient and a hairline of light along
its top edge, so it reads as a raised surface rather than a flat swatch.
Primary is copper, secondary is paper, and the arrow circle matches: copper
on paper, cream on copper. Hovering lifts the plate two pixels and nudges the
arrow a little further right. Pressing it brightens the plate, fades the
others to 22%, and only then moves the page — 170ms, short enough to read as
responsiveness, long enough to confirm the pick.

| Key | Does |
|---|---|
| `1`–`9` | Pick that button |
| `↑` `↓` | Move between buttons |
| `Enter` | Commit the focused button |
| `Backspace` | Back one step |

The shortcuts are announced to assistive tech via `aria-keyshortcuts` but
nothing is printed on the buttons — visible keycaps were clutter on a page
that is mostly buttons. Number keys are ignored while a form field has focus,
so typing a ZIP code never navigates.

### Between slides

A change of screen is a dissolve, not a cut. The outgoing slide fades over
200ms before the next one is built, and the incoming one settles in over
340ms — mostly opacity, with 6px of movement to give the change a direction.
The surface flips at the *top* of the fade rather than after it, so going
from cream to dark crosses the ground and the content over together instead
of snapping once the words have gone.

The commit animation on a button is 120ms, so a click reaches new content in
about 320ms all told. A second click during a fade cancels the first rather
than queueing behind it, so nothing can strand the page half-faded.

Everything here is suppressed under `prefers-reduced-motion`, where the swap
is immediate.

### Background music

A capsule in the bottom left: play/pause and four bars that move only while
something is playing, so the control doubles as the status. Hovering or
tabbing into it slides out previous, next, which track of six, and volume.
It folds away again when you leave. On touch there is no hover, so the panel
simply stays out.

It lives outside the stage, so it survives every slide change — it must never
restart when the page moves on, and the test checks exactly that.

**A film silences it.** The films carry narration and two voices at once is
nobody's idea of calm, so the music pauses the moment a film starts and the
capsule fades back, then it resumes from the same spot, fading in, when the
film ends. Leaving a film part-way through also brings it back. It pauses
rather than turning down because iOS ignores a page's volume setting, so a
quieter level would still play at full volume on an iPhone. `tools/duck.html` checks this in real time (serve the project and
open it); `tools/music.html` runs on a virtual clock, which never really plays
media.

The playlist and the starting level are both in
`data/funnel.js` under `music`, so they travel with the client rather than
living in code. A finished track rolls into the next and wraps at the end, so
there is sound throughout.

**On autoplay.** It does autoplay. The track starts at page load, in time,
before the visitor touches anything — but silently for the first moment,
because that is the only shape of autoplay a browser will allow.

The trick is the element. A browser refuses to autoplay an `<audio>` element
outright, with or without sound; it permits a *muted* `<video>` one. So the
player is a hidden `<video>` with no picture in it. That is the whole reason
for the odd choice, and it is worth not tidying away later.

The mute lifts on the first click, keypress or tap anywhere, and the level
fades up over about a second. Because the track has been running since load
it does not begin — it becomes audible, already a few bars in, which is much
closer to walking into a room with music in it. On this funnel the first
touch is the sign-in button, so the wait is short. Until then the capsule
says so rather than pretending: the bars dim and the tooltip reads that the
music is playing silently.

If sound is still refused when the mute lifts — a gesture the browser does
not count as one — the player falls back to silence and keeps running rather
than dying mid-bar, then waits for the next touch.

`tools/autoplay.html` checks this under the browser's real autoplay policy,
with no flag relaxing it, and with a genuinely trusted click delivered from
outside the page: an in-page `dispatchEvent` grants no user activation, so
testing with one would prove the opposite of what a visitor gets.

### Images

Photography of a room like this is the argument, so `plates` renders big: one
image fills the column at 16:9, two sit side by side at 4:3, three put the
lead across the top. Heights are capped against the viewport so the buttons
never fall off the bottom of the screen.

### The drifting light

One layer behind everything, two blurred colour fields drifting on 38 and 53
second cycles so it never visibly repeats. It stops entirely under
`prefers-reduced-motion`.

It paints differently depending on the surface, and the colour is defined per
surface rather than faded between, so whichever one is not in use is genuinely
empty and cannot bleed through mid-transition.

**Dark screens** get light from two directions, the way the room does.

**Light screens** get one copper bloom, low and right — the corner nothing is
ever set in. It is two overlapping lobes rather than one, because a single
radial gradient reads as exactly what it is: a circle. Offset and blurred
together they read as one soft shape.

The positions in the CSS look wrong until you remember the span is inset by
-30%, so it is 160% of the viewport: 69% across that box is 80% across the
screen. Equal percentages give an ellipse rather than a circle for the same
reason, which is why the two numbers differ.

The welcome screen is a single pinned column — the pitch and the sign-in
panel both on the left — over a full-bleed photograph, on the light surface.

### The film

Each film slide runs as a sequence rather than a page:

1. **Black.** The slide's eyebrow appears in the middle of it at display
   size — a title card. Under it, a countdown ticks three, two, one at 900ms
   a beat. Clicking the card skips the whole preamble.
2. **The dissolve.** The card fades out over 900ms while the picture fades in
   over 1.5 seconds, so for a beat they overlap and the type seems to sink
   into the room.
3. **The film.** Near-fullscreen — 84vh, capped at 58rem — with a margin of
   dark all round, so it reads as something framed rather than a browser gone
   fullscreen. Nothing on screen names the video, its length, or its
   production state.
4. **The end card.** The picture dims behind a soft scrim and the single way
   onward settles into the middle of the frame.

### Film controls

Play/pause, a scrubber, elapsed and total time, mute, and fullscreen — built
rather than native, because the browser's own bar drops a grey Chrome widget
into a copper room.

They stay out of the way while the film runs and come back on hover, on
keyboard focus, or any time it is paused. A paused film with hidden controls
is a puzzle, so pausing pins them open. The thin copper progress line is what
shows while they are hidden; it steps aside when the full bar appears. On a
touch screen there is no hover to reveal anything, so the bar simply stays.

The scrubber is a real `<input type="range">`, which makes it keyboard
operable for free — arrows nudge, Home and End jump — and it is styled to
read as the progress line it replaces rather than as a form control. **Skip**
moved to the top corner so the bar owns the bottom edge.

The card is the slide's `eyebrow` field and the count is `"countdown": 3` on
the slide, so both are content rather than code. A film slide with no eyebrow
skips straight to step 3; one with no `countdown` holds the card for two and a
half seconds and then dissolves. The count is suppressed entirely under
`prefers-reduced-motion`.

### The footage

| File | Where it plays |
|---|---|
| `bg-spa-lounge.jpg` | Behind the sign-in |
| `V1.mp4` | S1, the hook |
| `V2.mp4` | S2, the room |
| `V3.mp4` | S6, the insider film |
| `V4.mp4` | S7a, "every part of you", which leads into the focus menu |
| `V5.mp4` | S8a, the first-time film (a member falling asleep her first hour), which leads into S8 |
| `V6.mp4` | S7c, the Mechanism cinema film ("what's actually in the room") |
| `RWT1.mp4`, `ID-J1.mp4`, `ID-J2.mp4`, `ID-J3.mp4` | Unused: earlier cuts of the films, replaced by V1–V3 in November 2026 |
| `lounge-floor.jpg` | S8: a real photo of the Lounge floor (web copy of `S8.png`) |
| `system-advanced.jpg`, `system-elite.jpg`, `system-elite-2.jpg` | S11a, S11b, S11c: the system banners, shown whole (web copies of `advanced.png`, `elite1.png`, `elite 2.png`) |
| `home-evening.jpg` | S5 |
| `lounge.jpg`, `home-living.jpg` | Unused: earlier stand-in renders |
| `rwt-lounge.png` | The Radiant Wave Lounge lockup, on the sign-in |
| `ID-rwt2.mp4` | Unused — the sign-in's earlier film background |
| `radiant-wave-lounge.png` | Unused — the sign-in's earlier lockup |

**Film masters stay out of `assets/media`.** The full-resolution exports
(2560×1440, 60fps, 150–205MB each) live in `footage-masters/`, which is
git-ignored. What the page serves are web encodes: 1080p, 30fps, H.264 at
CRF 23 capped at 6 Mbps, AAC 128k, with `faststart` so playback begins before
the download finishes. For a new cut, drop the master in `footage-masters/`
and run the command below.

V6 (S7c, the Mechanism film) was delivered and encoded on 15 November 2026.
The edit sheet in S7c's slide note estimated ~35s; the delivered cut runs
76s, so `"seconds"` on that block was updated to match. That field only
drives the placeholder-pacing timer used before a block has a `"src"`
(`assets/js/blocks.js`), so the longer runtime has no other effect now that
V6 has one.

V5 (S8a, the first-time film) was delivered on 1 December 2026: a 21s cut,
master in `footage-masters/V5.mp4`, encoded with the command below. It plays
on its own cinema slide between S7's "Sounds like me" and S8.

V1–V4 were re-cut and re-uploaded on 13 November 2026 (the earlier masters
are kept as `footage-masters/V1-prev-2026-11-12.mp4` etc.). The new V1 and V2
masters are already trimmed to length at the edit, so the old `-t 38.861` /
`-t 48.010` workaround for a held end logo no longer applies — encode the
full file. If a future cut holds the end logo too long again, trim with
`-t <seconds>` before the output file, plus
`-af "afade=t=out:st=<t-0.5>:d=0.5"` so the sound eases out.

```
ffmpeg -i footage-masters/V1.mp4 -vf "scale=1920:1080:flags=lanczos,fps=30" -c:v libx264 -preset slow -crf 23 -maxrate 6M -bufsize 12M -profile:v high -pix_fmt yuv420p -c:a aac -b:a 128k -ac 2 -movflags +faststart assets/media/V1.mp4
```

The stills came across from RhemaWave-v3. The lounge render was 2.2MB and is
recompressed to 170KB; the evening shot is a frame lifted from that project's
footage. Every one carries a caption saying what it actually shows, because
they are renders and stills of other rooms and a product page should not imply
a configuration it is not photographing.

A slide gets a background with `"background"`, and it takes either a film or
a still:

```js
"background": { "video": "assets/media/….mp4" }   // S1 and S2
"background": { "image": "assets/media/….jpg" }   // the sign-in
```

Both sit in the same layer under the same scrim, so a slide can swap one for
the other and nothing else has to know. A film is always muted and looped —
that is the only autoplay a browser allows unasked. The drifting light layer
stands down wherever there is a background at all.

**Consecutive slides sharing a background keep the same element.** S1 and S2
both carry the copper still, and it is deliberately not torn down and rebuilt
between them; doing so would flash a black frame in the middle of the film
sequence. The test pins this.

A still gets two things a film does not. It drifts, very slowly, because a
static picture sits behind a title card that holds for several seconds and
would otherwise read as dead — and it gets a lighter scrim, because footage
carries its own contrast and a photograph behind the film scrim may as well
not be there. The drift is off under `prefers-reduced-motion`.

Copy note: the guide's calls to action were in capitals. They are sentence case
here — shouting contradicts the calm the whole thing is selling. Easy to change
back in the JSON if you disagree.

---

## When the real footage lands

Autoplay **with sound** is blocked by every browser until the `play()` call
itself happens inside a user gesture — a click, in the same instant, on the
same page. Nothing in this code can change that; it is a rule the browser
enforces, and it exists because of autoplaying ads.

So the player only ever tries the one way: with sound. There is no muted
fallback. If a film starts from a real click — tapping the title card to
skip the countdown, or the play button itself — that click is the gesture,
and it plays with sound immediately. If the countdown is left to run out on
its own, the browser has nothing to call a gesture, refuses the unmuted
`play()`, and the film hands itself back as a plain play button rather than
starting silently. The visitor always gets sound or a clear invitation to
start it themselves — never footage playing with the sound off and no
obvious way to notice.

Two things follow. First, these films are narration-driven, so a visitor who
waits out the countdown and then taps play should not be missing anything —
the opening seconds of V1 should still read as an opening even on a second
start. Second, this is a genuine trade-off against the ambient, nobody-has-
to-touch-anything feel of the countdown: the price of "it may always need one
click" is that the film is never shown muted without saying so.

A **Skip** control sits in the corner while a film plays. Skipping is the
same as pressing the slide's main button: the film stops and the visitor
moves straight on to the next part, and the skip is noted on their record. Without it a visitor
is held for 22 to 30 seconds with no way out, which is worse on a second visit
than the pacing is worth. Say the word and I will take it out.
