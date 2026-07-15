<style>{literal}
.wcpx-armory { display: grid; grid-template-columns: 130px 1fr 130px; gap: 1rem; align-items: start; margin: 1.2rem 0 1.6rem; }
.wcpx-armory .col-items { display: grid; grid-template-columns: 1fr; gap: 0.4rem; }
.wcpx-armory .col-items.right { justify-items: end; }
.wcpx-armory .slot, .wcpx-armory-bottom .slot { border: 1px solid #333c; border-radius: 4px; padding: 4px 6px; background: #0e1a2e; font-size: 0.85rem; min-height: 42px; display: flex; align-items: center; }
.wcpx-armory .slot.empty, .wcpx-armory-bottom .slot.empty { opacity: 0.35; font-style: italic; }
.wcpx-armory .slot a, .wcpx-armory-bottom .slot a { color: #d4d4d4 !important; text-decoration: none !important; }
.wcpx-armory .slot a:hover, .wcpx-armory-bottom .slot a:hover { color: #ffffff !important; }
.wcpx-avatar { text-align: center; padding: 12px 0; }
.wcpx-avatar .name { font-size: 1.6rem; font-weight: bold; color: #ffcc44; }
.wcpx-avatar .race-class { color: #cccccc; }
.wcpx-avatar .level-badge { display: inline-block; background: #333; color: #ffcc44; font-weight: bold; padding: 3px 12px; border-radius: 3px; margin: 8px 0; font-size: 0.9rem; letter-spacing: 0.05em; }
.wcpx-armory-bottom { display: flex; justify-content: center; gap: 0.6rem; margin: 0.4rem 0 1.5rem; }
.wcpx-armory-bottom .slot { min-width: 240px; }
.wcpx-progression { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.6rem; margin: 1.2rem 0; }
.wcpx-progression .stat-card { background: #0e1a2e; border: 1px solid #333c; border-radius: 4px; padding: 8px 12px; text-align: center; }
.wcpx-progression .stat-card .val { font-size: 1.4rem; font-weight: bold; color: #ffcc44; }
.wcpx-progression .stat-card .lbl { font-size: 0.75rem; color: #888; text-transform: uppercase; letter-spacing: 0.05em; }
{/literal}</style>

<div class="wcpx-page">
  <h2>Preview: Import {$char.name|escape}</h2>

  {if !$source_trusted}
    <div class="alert alert-danger">
      <strong>&#9888; Source not trusted:</strong> the server that issued this
      file is not in this server's whitelist. Import will fail if you
      proceed. Contact an admin.
    </div>
  {/if}
  {if $already_imported}
    <div class="alert alert-danger">
      <strong>&#9888; Already imported:</strong> this specific file has been
      imported here before. It can only be used once per server.
    </div>
  {/if}
  {foreach from=$warnings item=w}
    <div class="alert alert-warning">{$w|escape}</div>
  {/foreach}

  {* Armory-style character sheet with visual equipment slots *}
  <div class="wcpx-armory">
    <div class="col-items">
      {* Left column: head/neck/shoulders/back/chest/body/tabard/wrists *}
      {foreach from=[['slot'=>0,'label'=>'Head'],['slot'=>1,'label'=>'Neck'],['slot'=>2,'label'=>'Shoulders'],['slot'=>14,'label'=>'Back'],['slot'=>4,'label'=>'Chest'],['slot'=>3,'label'=>'Shirt'],['slot'=>18,'label'=>'Tabard'],['slot'=>8,'label'=>'Wrists']] item=s}
        {if isset($items[$s.slot])}
          <div class="slot">
            <a href="/item/2/{$items[$s.slot].item_id}" rel="item={$items[$s.slot].item_id}" data-realm="2" target="_blank">
              {$items[$s.slot].item_name|escape}
            </a>
          </div>
        {else}
          <div class="slot empty">— {$s.label} —</div>
        {/if}
      {/foreach}
    </div>

    <div class="wcpx-avatar">
      <div class="name" style="color: {if $char.faction == 'alliance'}#8a9dff{else}#ff7070{/if};">
        {$char.name|escape}
      </div>
      <div class="race-class">{$race_name|escape} {$class_name|escape}</div>
      <div class="level-badge">Level {$char.level}</div>
      <div style="color: #888; font-size: 0.85rem;">
        {$char.faction|capitalize}
      </div>
    </div>

    <div class="col-items right">
      {* Right column: hands/waist/legs/feet/finger1/finger2/trinket1/trinket2 *}
      {foreach from=[['slot'=>9,'label'=>'Hands'],['slot'=>5,'label'=>'Waist'],['slot'=>6,'label'=>'Legs'],['slot'=>7,'label'=>'Feet'],['slot'=>10,'label'=>'Ring 1'],['slot'=>11,'label'=>'Ring 2'],['slot'=>12,'label'=>'Trinket 1'],['slot'=>13,'label'=>'Trinket 2']] item=s}
        {if isset($items[$s.slot])}
          <div class="slot">
            <a href="/item/2/{$items[$s.slot].item_id}" rel="item={$items[$s.slot].item_id}" data-realm="2" target="_blank">
              {$items[$s.slot].item_name|escape}
            </a>
          </div>
        {else}
          <div class="slot empty">— {$s.label} —</div>
        {/if}
      {/foreach}
    </div>
  </div>

  <div class="wcpx-armory-bottom">
    {foreach from=[['slot'=>15,'label'=>'Main Hand'],['slot'=>16,'label'=>'Off Hand'],['slot'=>17,'label'=>'Ranged']] item=s}
      {if isset($items[$s.slot])}
        <div class="slot">
          <a href="/item/2/{$items[$s.slot].item_id}" rel="item={$items[$s.slot].item_id}" data-realm="2" target="_blank">
            {$items[$s.slot].item_name|escape}
          </a>
        </div>
      {else}
        <div class="slot empty" style="min-width:200px; text-align:center;">— {$s.label} —</div>
      {/if}
    {/foreach}
  </div>

  <p class="text-muted" style="font-size:0.85rem; text-align:center;">
    Base items only &mdash; enchants, gems, sockets and durability are NOT
    transferred. Click an item to open its detail page on this server.
  </p>

  {if $mounts}
    <h3 style="margin-top: 2rem;">Mounts learned ({$mounts|count})</h3>
    <div class="wcpx-mounts">
      {foreach from=$mounts item=m}
        <a href="https://www.wowhead.com/wotlk/spell={$m.spell_id}" target="_blank" rel="noopener"
           class="mount-tile" title="{$m.spell_name|escape} — open on Wowhead">
          <span class="fallback">&#127943;</span>
          <div class="mount-name">{$m.spell_name|escape}</div>
        </a>
      {/foreach}
    </div>
    <style>{literal}
      .wcpx-mounts { display: grid; grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); gap: 0.6rem; margin: 0.8rem 0 1.5rem; }
      .mount-tile { display: block; text-align: center; background: #0e1a2e; border: 1px solid #333c; border-radius: 4px; padding: 6px 4px; color: #d4d4d4 !important; text-decoration: none !important; font-size: 0.75rem; transition: background 0.15s; }
      .mount-tile:hover { background: #1a2c48; color: #ffffff !important; }
      .mount-tile img { width: 40px; height: 40px; border-radius: 3px; margin-bottom: 4px; }
      .mount-tile .fallback { width: 40px; height: 40px; margin: 0 auto 4px; background: #223; border-radius: 3px; line-height: 40px; color: #556; font-size: 1.4rem; }
      .mount-tile .mount-name { line-height: 1.15; }
    {/literal}</style>
  {/if}

  <h3 style="margin-top: 2rem;">Progression</h3>
  <div class="wcpx-progression">
    <div class="stat-card"><div class="val">{$counts.spells}</div><div class="lbl">Spells (incl. mounts)</div></div>
    <div class="stat-card"><div class="val">{$counts.achievements}</div><div class="lbl">Achievements</div></div>
    <div class="stat-card"><div class="val">{$counts.talents}</div><div class="lbl">Talents</div></div>
    <div class="stat-card"><div class="val">{$counts.reputation}</div><div class="lbl">Reputation factions</div></div>
    <div class="stat-card"><div class="val">{$counts.skills}</div><div class="lbl">Skills</div></div>
    <div class="stat-card"><div class="val">{$counts.titles}</div><div class="lbl">Titles</div></div>
  </div>

  <h3>Source server</h3>
  <p>
    {$source_name|escape} ({$source_core|escape}) &mdash;
    signed {$issued_at|escape}
  </p>

  <hr>
  {if $can_proceed}
    <form method="post" action="{$url_confirm}">
      <p>
        Confirm import for <strong>{$price_eur} &euro;</strong>. You'll be
        redirected to our payment provider. After payment the character will
        be created on your account and you'll pick a final name at first login.
      </p>
      <button type="submit" class="btn btn-success btn-lg">
        Confirm &amp; pay {$price_eur} &euro;
      </button>
      <a href="{$url_import}" class="btn btn-secondary">Cancel</a>
    </form>
    <p class="text-muted mt-2"><small>Preview expires in 15 minutes.</small></p>
  {else}
    <p><strong>Cannot proceed.</strong> Address the warnings above and try again.</p>
    <a href="{$url_import}" class="btn btn-secondary">Back</a>
  {/if}
</div>
