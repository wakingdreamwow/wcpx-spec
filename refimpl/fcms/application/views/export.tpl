<div class="wcpx-page">
  <h2>Export a character</h2>

  <p class="lead">
    Download a signed <code>.wcpx</code> file containing your character's
    level, achievements, mounts, reputation, and skills. Items are NOT
    included. The file works forever and can be imported into any
    WCPX-compatible server.
  </p>

  {if $error}
    <div class="alert alert-danger">{$error|escape}</div>
  {/if}

  <form method="post" action="{$url_submit}">
    <div class="form-group">
      <label>Character</label>
      <select name="character_id" required class="form-control">
        {foreach from=$characters item=c}
          <option value="{$c.guid}">
            {$c.name|escape} &mdash; level {$c.level}
            {if $c.class_name}, {$c.class_name|escape}{/if}
          </option>
        {/foreach}
      </select>
    </div>

    <div class="form-group">
      <label>Passphrase</label>
      <input type="password" name="passphrase" required minlength="12"
             class="form-control"
             placeholder="Minimum 12 characters. You'll need this again to import.">
      <small class="text-muted">
        The passphrase encrypts your file. If you lose it, the file is
        <strong>unrecoverable</strong> &mdash; nobody, not even us, can
        decrypt it. Save it somewhere safe.
      </small>
    </div>

    <button type="submit" class="btn btn-primary">Download .wcpx</button>
  </form>

  <hr>
  <h4>Free export quota</h4>
  <p>
    You get <strong>1 free export per account every 30 days</strong>.
    Additional exports in the same window cost {$extra_price_eur} &euro;.
  </p>
</div>
