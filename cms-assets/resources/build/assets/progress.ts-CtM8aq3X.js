import{a as e,i as t,n,o as r,r as i}from"./Config.ts-CMTyoefP.js";import{t as a}from"./decorate-B3KLIx2E-B3KLIx2E.js";import{c as o,d as s,i as c,n as l,r as u}from"./decorators-DxurTT8g.js";var d=new WeakMap,f=new WeakMap,p=new WeakMap,m=new WeakMap,h=new WeakMap,g=new WeakMap,_=new WeakMap,v=new WeakMap,y=new WeakMap,b=new WeakMap,x=new WeakMap,S=new WeakMap,C=new WeakSet,w=class extends u{constructor(...t){super(...t),e(this,C),this.progress=0,this.failed=!1,this.color=`currentColor`,this.bgColor=`#a3afbb`,this.failColor=`#da5a47`,this.label=`Progress`,this.autoComplete=!1,i(this,d,null),i(this,f,0),i(this,p,0),i(this,m,0),i(this,h,0),i(this,g,0),i(this,_,null),i(this,v,null),i(this,y,0),i(this,b,null),i(this,x,0),i(this,S,!1)}connectedCallback(){super.connectedCallback(),n(S,this,window.matchMedia(`(prefers-reduced-motion: reduce)`).matches),this.hasUpdated&&r(C,this,T).call(this)}disconnectedCallback(){r(C,this,M).call(this),super.disconnectedCallback()}firstUpdated(){n(d,this,this.renderRoot.querySelector(`canvas`)),r(C,this,E).call(this),r(C,this,D).call(this)}updated(e){e.has(`progress`)?r(C,this,D).call(this):(e.has(`color`)||e.has(`bgColor`)||e.has(`failColor`)||e.has(`failed`))&&r(C,this,k).call(this)}get canvas(){return t(d,this)}get prefersReducedMotion(){return t(S,this)}runCompleteAnimation(){return new Promise(e=>{t(S,this)?(n(g,this,1),t(d,this)&&(t(d,this).style.opacity=`0`),r(C,this,k).call(this),e()):r(C,this,j).call(this,1,()=>{t(d,this)&&(t(d,this).style.transition=`opacity 0.4s`,t(d,this).style.opacity=`0`),setTimeout(e,400)})})}async complete(){await this.runCompleteAnimation(),this.dispatchEvent(new CustomEvent(`craft-complete`,{bubbles:!0,composed:!0}))}render(){let e=this.progress>=0?this.progress:void 0;return o`
      <canvas
        part="canvas"
        role="progressbar"
        aria-valuenow=${e??c}
        aria-valuemin="0"
        aria-valuemax="100"
        aria-label=${this.label}
      ></canvas>
      <span class="visually-hidden">
        ${this.failed?`Failed`:this.progress<0?`Loading`:`${this.progress}%`}
      </span>
    `}};function T(){if(this.progress<0)t(b,this)===null&&r(C,this,O).call(this);else if(t(v,this)){let{targetEndPos:e,callback:n}=t(v,this);r(C,this,j).call(this,e,n)}}function E(){let e=getComputedStyle(this),r=this.getBoundingClientRect().width||parseFloat(e.getPropertyValue(`--_size`)),i=parseFloat(e.getPropertyValue(`--_stroke-width`)),a=window.devicePixelRatio>1?2:1;n(f,this,r*a),n(p,this,t(f,this)/2),n(h,this,i*a),n(m,this,(r/2-i/2)*a),t(d,this)&&(t(d,this).width=t(f,this),t(d,this).height=t(f,this))}function D(){if(this.progress>=0&&t(b,this)!==null&&(cancelAnimationFrame(t(b,this)),n(b,this,null),n(y,this,0)),this.progress<0){t(b,this)===null&&r(C,this,O).call(this);return}let e=this.progress/100;this.autoComplete&&this.progress>=100&&t(x,this)<100?(n(x,this,this.progress),this.complete()):(t(x,this)>0&&this.progress>t(x,this)&&!t(S,this)?r(C,this,j).call(this,e):(n(g,this,e),r(C,this,k).call(this)),n(x,this,this.progress))}function O(){if(t(S,this)){n(g,this,.25),r(C,this,k).call(this);return}let e=()=>{n(y,this,t(y,this)+.05),n(g,this,.15+.1*Math.sin(t(y,this)*3)),r(C,this,k).call(this),n(b,this,requestAnimationFrame(e))};n(b,this,requestAnimationFrame(e))}function k(){let e=t(d,this)?.getContext(`2d`);if(!e)return;if(e.clearRect(0,0,t(f,this),t(f,this)),this.failed){r(C,this,A).call(this,e,this.failColor,1,0);return}let n=getComputedStyle(this).getPropertyValue(`--c-progress-track-color`).trim();if(r(C,this,A).call(this,e,n||this.bgColor,1,0),t(g,this)>0){let n=this.progress<0?t(y,this):-Math.PI/2;r(C,this,A).call(this,e,this.color,t(g,this),n)}}function A(e,n,r,i){e.strokeStyle=n.toLowerCase()===`currentcolor`?getComputedStyle(this).color:n,e.lineWidth=t(h,this),e.lineCap=`round`,e.beginPath(),e.arc(t(p,this),t(p,this),t(m,this),i,i+r*2*Math.PI),e.stroke()}function j(e,i){r(C,this,M).call(this),n(v,this,{targetEndPos:e,callback:i});let a=performance.now(),o=t(g,this),s=t=>{let c=t-a,l=Math.min(c/500,1),u=1-(1-l)**3;n(g,this,o+(e-o)*u),r(C,this,k).call(this),l<1?n(_,this,requestAnimationFrame(s)):(n(_,this,null),n(v,this,null),i?.())};n(_,this,requestAnimationFrame(s))}function M(){t(_,this)!==null&&(cancelAnimationFrame(t(_,this)),n(_,this,null)),t(b,this)!==null&&(cancelAnimationFrame(t(b,this)),n(b,this,null))}w.styles=s`
    :host {
      --_size: var(--c-progress-size, 16px);
      --_stroke-width: var(--c-progress-stroke-width, 3px);

      display: inline-block;
      position: relative;
      width: var(--_size);
      height: var(--_size);
    }

    canvas {
      position: absolute;
      inset-block-start: 0;
      inset-inline-start: 0;
      width: var(--_size);
      height: var(--_size);
    }

    .visually-hidden {
      position: absolute;
      width: 1px;
      height: 1px;
      padding: 0;
      margin: -1px;
      overflow: hidden;
      clip: rect(0, 0, 0, 0);
      white-space: nowrap;
      border: 0;
    }
  `,a([l({type:Number})],w.prototype,`progress`,void 0),a([l({type:Boolean})],w.prototype,`failed`,void 0),a([l({type:String})],w.prototype,`color`,void 0),a([l({type:String,attribute:`bg-color`})],w.prototype,`bgColor`,void 0),a([l({type:String,attribute:`fail-color`})],w.prototype,`failColor`,void 0),a([l({type:String})],w.prototype,`label`,void 0),a([l({type:Boolean,attribute:`auto-complete`})],w.prototype,`autoComplete`,void 0),customElements.get(`craft-progress`)||customElements.define(`craft-progress`,w);