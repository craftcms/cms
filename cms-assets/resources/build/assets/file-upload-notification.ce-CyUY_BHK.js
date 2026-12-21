import{n as e,r as t}from"./translate.ts-Bwy_d8K7.js";import{c as n,i as r,n as i,r as a}from"./decorators-DxurTT8g.js";import{t as o}from"./custom-element-DfQM5z2l.js";import"./cp-TD45o93j.js";import{t as s}from"./decorate-B3KLIx2E.js";var c=class extends a{constructor(...e){super(...e),this.multiple=!1,this.discards=!1}createRenderRoot(){return this}resolve(e){this.dispatchEvent(new CustomEvent(`craft-conflict-resolve`,{detail:e,bubbles:!0,composed:!0}))}render(){let t=n`<craft-button @click=${()=>this.resolve(`cancel`)}
      >${this.discards?e(`Discard upload`):e(`Cancel`)}</craft-button
    >`,r=n`<craft-button @click=${()=>this.resolve(`keepBoth`)}
      >${this.multiple?e(`Keep all`):e(`Keep both`)}</craft-button
    >`,i=n`<craft-button
      variant="danger"
      @click=${()=>this.resolve(`replace`)}
      >${e(`Replace`)}</craft-button
    >`;return this.discards?n`${r}${t}${i}`:n`${t}${r}${i}`}};s([i({type:Boolean})],c.prototype,`multiple`,void 0),s([i({type:Boolean})],c.prototype,`discards`,void 0),c=s([o(`craft-asset-conflict-resolution`)],c);var l=class extends a{constructor(...e){super(...e),this.loaded=0,this.total=0,this.speed=0,this.state=`ready`,this.message=``,this.canPause=!1}createRenderRoot(){return this}requestAction(e){this.dispatchEvent(new CustomEvent(`craft-upload-${e}`,{bubbles:!0,composed:!0}))}render(){let i=this.state===`failed`,a=this.state===`paused`,o=a?e(`Upload paused.`):this.state===`completing`?e(`Saving file…`):this.message,s=this.state===`uploading`&&this.speed>0&&this.loaded<this.total;return n`
      <div class="flex flex-col items-start gap-2">
        <progress
          class="w-full"
          .max=${this.total}
          .value=${this.loaded}
          aria-label=${e(`Upload progress`)}
          ?hidden=${i}
        ></progress>
        <span class="wrap-anywhere" ?hidden=${i}>
          ${e(`{loaded} of {total}`,{loaded:u(this.loaded),total:u(this.total)})}${s?n` · ${e(`{speed}/s`,{speed:u(this.speed)})} ·
                ${e(`{time} left`,{time:t(Math.ceil((this.total-this.loaded)/this.speed))})}`:r}
        </span>
        <span class="wrap-anywhere" ?hidden=${!o}>${o}</span>
        <div class="flex flex-wrap gap-2">
          <craft-button
            ?hidden=${!this.canPause&&!a}
            @click=${()=>this.requestAction(a?`resume`:`pause`)}
            >${e(a?`Resume`:`Pause`)}</craft-button
          >
          <craft-button
            ?hidden=${!i}
            @click=${()=>this.requestAction(`retry`)}
            >${e(`Retry`)}</craft-button
          >
          <craft-button
            ?disabled=${this.state===`completing`}
            @click=${()=>this.requestAction(`cancel`)}
            >${e(`Cancel`)}</craft-button
          >
        </div>
      </div>
    `}};s([i({type:Number})],l.prototype,`loaded`,void 0),s([i({type:Number})],l.prototype,`total`,void 0),s([i({type:Number})],l.prototype,`speed`,void 0),s([i()],l.prototype,`state`,void 0),s([i()],l.prototype,`message`,void 0),s([i({type:Boolean})],l.prototype,`canPause`,void 0),l=s([o(`craft-file-upload-notification`)],l);function u(e){let t=[`byte`,`kilobyte`,`megabyte`,`gigabyte`,`terabyte`],n=Math.min(Math.floor(Math.log10(Math.max(e,1))/3),t.length-1);return new Intl.NumberFormat(document.documentElement.lang||void 0,{style:`unit`,unit:t[n],unitDisplay:`short`,maximumFractionDigits:1}).format(e/1e3**n)}export{u as n,c as r,l as t};