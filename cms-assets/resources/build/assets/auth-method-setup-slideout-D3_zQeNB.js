import{n as e,t}from"./craft-global-D9F7jfPF.js";import{n}from"./recovery-codes-setup-CjQ_UGET.js";import{n as r}from"./translate.ts-Bwy_d8K7.js";var i=e(n);Object.assign(i,{defaults:n.defaults,instances:n.instances,openPanels:n.openPanels,positionProp:n.positionProp,totalPanels:n.totalPanels,addPanel:n.addPanel,removePanel:n.removePanel,updateStyles:n.updateStyles}),t({Slideout:i});var a=class e extends n{constructor(t){super(),this.methodName=null,new.target===e&&this.initSetup(t)}initSetup(e){this.methodName=e.methodName;let t=`
<div class="slideout__body">${e.html}</div>
<div class="slideout__footer">
  <div class="flex-grow"></div>
  <div class="flex flex-nowrap">
    <craft-button type="button" class="auth-method-close-btn">${r(`Cancel`)}</craft-button>
  </div>
</div>
`;super.init(t,{containerAttributes:{id:e.containerId}});for(let e of this.container.querySelectorAll(`[id*="qr-code-wrapper"] svg`))e.setAttribute(`role`,`img`),e.setAttribute(`aria-label`,r(`QR Code`))}showSuccess(){let e=r(`{name} added successfully.`,{name:this.methodName}),t=this.container;for(let n of t.querySelectorAll(`.slideout__body`))n.classList.add(`auth-method-setup-success`),n.innerHTML=`
        <craft-icon name="circle-check"></craft-icon>
        <h1 class="auth-method-setup-success-message" tabindex="-1">${e}</h1>
      `;this.labelByHeading(),t.querySelector(`.auth-method-setup-success-message`)?.focus();for(let e of t.querySelectorAll(`.auth-method-close-btn`))e.textContent=r(`Close`)}};export{a as t};