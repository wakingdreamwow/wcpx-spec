<div class="wcpx-page text-center">
  <h2>Finalizing import…</h2>
  <p>Waiting for payment confirmation from Stripe. This normally takes a
     few seconds. This page will refresh automatically.</p>
  <p class="text-muted">If nothing happens after 30 seconds, contact support
     with intent id <code>{$token|escape}</code>.</p>
</div>
<script>{literal}
  setTimeout(function(){ location.reload(); }, 5000);
{/literal}</script>
