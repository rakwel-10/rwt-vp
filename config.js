/* ------------------------------------------------------------------
   RWT-iDecide — installation config
   This is the only file you edit to point the engine at a CRM.
   Funnel content lives in data/funnel.js.
------------------------------------------------------------------- */
window.IDECIDE_CONFIG = {

  /* The funnel content lives in data/funnel.js, which index.html loads
     with a <script> tag. That is what lets the page run straight from a
     file:// URL with no server.

     Leave this null unless you would rather keep the funnel as a .json
     file fetched over http, in which case put its path here and remove
     the data/funnel.js <script> tag from index.html. */
  funnel: null,

  /* Where a completed lead goes. ------------------------------------
     Paste the GoHighLevel inbound-webhook URL into webhookUrl and the
     engine starts posting. Until then every submission is held in the
     browser and printed to the console so you can inspect the payload. */
  handoff: {
    webhookUrl: 'https://services.leadconnectorhq.com/hooks/y14wxEgktCr8R4Yr2dCf/webhook-trigger/OD9Sr6qXgd7riSI5953A',  // GHL workflow "iDecide Funnel – Lead Intake"
    method: 'POST',
    timeoutMs: 8000,
    /* Retry once on network failure, then keep the payload in
       sessionStorage under idecide:pending so nothing is lost. */
    retry: true
  },

  /* GoHighLevel pages the funnel sends people to. --------------------
     Buying an hour pack or a membership opens that product's GHL
     checkout. Home systems and every "Book a call" open the calendar.

     Every link below is the live GoHighLevel page (December 2026).
     ghl-placeholder.html is the stand-in to point one at while its GHL
     page is being rebuilt. A blank link ('') puts that button back on
     the funnel's own on-page form instead.
     The keys match the offer ids in data/funnel.js. */
  ghl: {
    checkout: {
      'hour-1':        'https://access.radiantwavelounge.com/hour-1',         // One-Hour Experience, $100 total, use within 90 days of purchase
      'pack-3':        'https://access.radiantwavelounge.com/hour-3',         // Three-Hour Pack, $157 total, use within 90 days
      'pack-10':       'https://access.radiantwavelounge.com/hour-10',        // Ten-Hour Pack, $379 total, use within 90 days
      'vita-recharge': 'https://access.radiantwavelounge.com/vita-recharge',  // Vita Recharge, $397 a month
      'vita-restore':  'https://access.radiantwavelounge.com/vita-restore',   // Vita Restore, $597 a month
      'vita-radiate':  'https://access.radiantwavelounge.com/vita-radiate'    // Vita Radiate, $897 a month
    },
    call: 'https://api.leadconnectorhq.com/widget/booking/EshpAngxKLpxdTWkVcWC',  // GHL "Sales Call" calendar (30 min, round robin): system sales calls and questions
    /* Append first_name, last_name, email and phone (whatever the
       visitor has already given) so GHL forms and calendars open
       pre-filled. The welcome form is a GHL embed, so those come from
       the contact GHL's script saves on submit (localStorage "_ud").
       UTM parameters are passed through either way. */
    prefill: true
  },

  /* The welcome screen is currently a hard gate: no name and email,
     no entry. That lives in the funnel file, not here — the welcome
     slide's form fields carry "required": true, and it has no skip.

     To let people in without identifying themselves, open
     data/funnel.js, drop those two "required" flags, and add
       "skip": { "label": "Look around first", "to": "S1" }
     to the same form block. */

  /* Add ?debug=1 to the URL to switch these on for one session. */
  debug: {
    showBuildNotes: false,     // production notes from the JSON
    showSlideIds: false,       // S3, S11c … beside each heading
    validateOnLoad: true       // dead ends + unreachable slides -> console
  }
};
