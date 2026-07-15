<div class="wcpx-page">
  <h2>Import a character</h2>

  <p class="lead">
    Upload a <code>.wcpx</code> file exported from any WCPX-compatible
    server. You'll see a preview of what will be created before you're
    asked to pay.
  </p>

  {if $error}
    <div class="alert alert-danger">{$error|escape}</div>
  {/if}

  <form method="post" action="{$url_upload}" enctype="multipart/form-data">
    <div class="form-group">
      <label>WCPX file</label>
      <input type="file" name="wcpx_file" accept=".wcpx" required class="form-control">
    </div>
    <div class="form-group">
      <label>Passphrase</label>
      <input type="password" name="passphrase" required minlength="4"
             class="form-control"
             placeholder="The passphrase you set when exporting.">
      <small class="text-muted">
        We use your passphrase to decrypt the file, show you what's inside,
        and store it encrypted for up to 15 minutes so we can complete the
        import after payment. We wipe it as soon as import completes.
      </small>
    </div>
    <button type="submit" class="btn btn-primary">Preview import</button>
  </form>

  <hr>
  <h4>Pricing</h4>
  <p>
    Import fee: <strong>{$price_eur} &euro;</strong> per character. You see the
    full preview <em>before</em> any payment.
  </p>
</div>
