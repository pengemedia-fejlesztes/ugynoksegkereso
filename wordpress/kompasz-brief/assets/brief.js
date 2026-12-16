'use strict';
(() => {
const cfg = kompaszBrief;
const el = document.getElementById('kbrief');
const langs = ['hu','de','en'];
const market = cfg.market;
const native = cfg.native;
let signIn = false;
const read = (store, key) => { try { return window[store].getItem(key); } catch { return null; } };
const save = (store, key, value) => {
    try { if (value) window[store].setItem(key, value); else window[store].removeItem(key); } catch { /* private browsing */ }
};
let manual = read('localStorage','kbLanguage');
const browserLang = navigator.languages.map(x => x.split('-')[0]).find(x => langs.includes(x));
let lang = langs.includes(manual) ? manual : browserLang || (langs.includes(market.language) ? market.language : 'en');
const t = (hu, de, en) => ({hu,de,en})[lang] || hu;
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
const choices = Object.values(cfg.services);
function serviceLabel(item) {
    const local = {
        'SEO és GEO': ['SEO und GEO','SEO and GEO'],
        'PPC és online hirdetések': ['PPC und Onlinewerbung','PPC and online advertising'],
        'AI és automatizáció': ['KI und Automatisierung','AI and automation'],
        'PR, márka és kreatív': ['PR, Branding und Kreation','PR, branding and creative'],
        'Social és tartalom': ['Social Media und Content','Social media and content'],
        'Web, webshop és szoftver': ['Web, Onlineshops und Software','Web, e-commerce and software'],
        'CRM, adat és stratégia': ['CRM, Daten und Strategie','CRM, data and strategy']
    };
    // The quotes module returns the compact menu name, not always the taxonomy name.
    const shortNames = {
        'SEO & GEO':'SEO és GEO',
        'PPC & hirdetés':'PPC és online hirdetések',
        'AI':'AI és automatizáció',
        'PR & kreatív':'PR, márka és kreatív',
        'Social & tartalom':'Social és tartalom',
        'Web & webshop':'Web, webshop és szoftver',
        'CRM & adat':'CRM, adat és stratégia'
    };
    const name = Object.hasOwn(shortNames,item.name) ? shortNames[item.name] : item.name;
    if (Object.hasOwn(local,name)) return t(item.name,...local[name]);
    const labels = {
        'ai-agent-fejlesztes': ['AI agent és chatbot','KI-Agenten und Chatbots','AI agents and chatbots'],
        'facebook-instagram-hirdetes': ['Meta hirdetések','Meta-Anzeigen','Meta ads'],
        'weboldal-keszites': ['Weboldal készítés','Webentwicklung','Web development'],
        'berelheto-webshop': ['Bérelhető webshop','Mietshops','Hosted online stores'],
        'tartalommarketing': ['Tartalommarketing','Content-Marketing','Content marketing'],
        'ki-automatisierung': ['AI és automatizálás','KI und Automatisierung','AI and automation'],
        'ki-seo-geo': ['AI SEO / GEO','KI-SEO und GEO','AI SEO / GEO'],
        'webdesign': ['Webdesign','Webdesign','Web design']
    };
    return lang!==market.language && labels[item.slug] ? t(...labels[item.slug]) : item.name;
}
const draftKey = `kbrief-${cfg.direct}-${cfg.selected}`;
const model = {
    request:'', service:cfg.services[cfg.selected]?.id || '', goal:'', min:'', max:'', city:'',
    company:'', website:'', industry:'', description:'', employees:'', direct:cfg.direct,
    budget:'', start:'', details:'', selection:[], name:cfg.user?.name, email:cfg.user?.email,
    ...cfg.user?.profile
};
let step = native ? 1 : location.hash === '#profile' && cfg.user ? 6 : location.hash.startsWith('#interest/') ? 7 : 1;
let results = [], busy = false, hint = '', lastInput = '', generatedFor = '';
if (!native && step === 1 && cfg.user) {
    const draft = read('sessionStorage',draftKey);
    if (draft) {
        save('sessionStorage',draftKey,null);
        const pending = JSON.parse(draft);
        if (pending.until > Date.now()) {
            Object.assign(model,pending.draft,{email:cfg.user.email,name:cfg.user.name,accepted:false});
            results = pending.results;
            step = 4;
        }
    }
}
const label = {
    company:()=>t('Cégnév','Firmenname','Company name'),
    industry:()=>t('Iparág','Branche','Industry'),
    title:()=>t('Projekt címe','Projekttitel','Project title'),
    goal:()=>t('Üzleti cél','Geschäftsziel','Business goal'),
    email:()=>t('E-mail-cím','E-Mail-Adresse','Email address'),
    name:()=>t('Teljes név','Vollständiger Name','Full name'),
    phone:()=>t('Telefonszám','Telefonnummer','Phone number'),
    service:()=>t('Szolgáltatás','Leistung','Service'),
    website:()=>t('Weboldal','Website','Website'),
    tasks:()=>t('Elvárt feladatok','Leistungen','Deliverables'),
    questions:()=>t('Kérdések az ügynökséghez','Fragen an die Agentur','Questions for the agency')
};
const input = (key,caption,attrs='',type='text') =>
    `<label class="kb-field"><span>${caption || label[key]()}</span><input name="${key}" type="${type}" value="${esc(model[key])}" ${attrs}></label>`;
const area = (key,caption,rows,max,attrs='') =>
    `<label class="kb-field"><span>${caption || label[key]()}</span><textarea rows="${rows}" name="${key}" maxlength="${max}" ${attrs}>${esc(model[key])}</textarea></label>`;
const check = (key,caption,attrs='') =>
    `<label class="kb-check"><input type="checkbox" name="${key}" ${model[key]?'checked':''} ${attrs}><span>${caption}</span></label>`;
const option = (id,name,value) => `<option value="${esc(id)}" ${String(id) === String(value)?'selected':''}>${esc(name)}</option>`;
const select = (key,caption,opts,required=true) => `<label class="kb-field"><span>${caption}</span><select name="${key}" ${required?'required':''}>${opts}</select></label>`;
const button = (action,caption,cls='kb-quiet') => `<button type="button" class="${cls}" data-action="${action}">${caption}</button>`;
const heading = (title,description) => `<h1 tabindex="-1">${title}</h1><p class="kb-lead">${description}</p>`;
const format = value => new Intl.NumberFormat(lang,{style:'currency',currency:market.currency,maximumFractionDigits:0}).format(value);
const unknown = () => t('Még nem tudom','Noch offen','Not sure yet');
function budgets() {
    const limits = market.limits.map(format);
    return [unknown(),`< ${limits[0]}`,...limits.slice(1).map((x,i)=>`${limits[i]} – ${x}`),`${limits.at(-1)} +`];
}
const starts = () => [t('Rugalmas','Flexibel','Flexible'), t('Azonnal','Sofort','Immediately'),t('Egy hónapon belül','Innerhalb eines Monats','Within a month'),t('1–3 hónapon belül','In 1–3 Monaten','Within 1–3 months')];
const list = (key,title,values) => select(key,title,values.map((name,i)=>option(i,name,model[key] || 0)).join(''));
function kind() {
    const slug = cfg.services[model.service]?.slug || '';
    if (/google-ads|ppc|facebook|werbung|meta-ads/.test(slug)) return 'ppc';
    if (/seo|keresooptimaliz/.test(slug)) return 'seo';
    if (/web|shop/.test(slug)) return 'web';
    return '';
}
function intro() {
    const examples = [t('Több webshopos vásárlást szeretnék Google Ads segítségével.','Mehr Bestellungen im Onlineshop über Google Ads.','I want more online orders through Google Ads.'),
        t('Jobb helyezést szeretnék a Google keresőben.','Unsere Sichtbarkeit bei Google verbessern.','Improve our Google search rankings.'),
        t('Új weboldalt szeretnék a cégemnek.','Eine neue Website für unser Unternehmen.','A new website for my company.')];
    return heading(t('Miben segíthetünk?','Wie können wir helfen?','What do you need help with?'),
        t('Írd le, mit szeretnél elérni. Segítünk megfogalmazni a feladatot és megtalálni a megfelelő csapatot.',
        'Beschreibe dein Ziel. Wir erstellen mit dir ein Briefing und finden passende Agenturen.',
        'Tell us about your goal. We’ll help you write a brief and find the right agencies.'))
        + (cfg.directName ? `<p class="kb-tag">${t('Kiválasztva','Ausgewählt','Selected')} · ${esc(cfg.directName)}</p>` : '')
        + area('request',t('A projekted','Dein Projekt','Your project'),5,4000,`required minlength="15" placeholder="${examples[0]}"`)
        + `<div class="kb-between"><label class="kb-file">+ ${t('Szöveg beolvasása','Text importieren','Import text')} (.txt, .md)<input type="file" accept=".txt,.md" id="kb-file"></label><small id="kb-count">${model.request.length} / 4000</small></div>
        <div class="kb-examples">${examples.map(x=>button('example',x,'kb-chip')).join('')}</div>
        ${select('service',label.service(),option('',t('Felismerés a leírásból','Automatisch erkennen','Detect from description'),model.service) + choices.map(x=>option(x.id,serviceLabel(x),model.service)).join(''),false)}
        ${cfg.ai ? check('consent',cfg.ai === 'claude' ? t(
        'Kérek AI-segítséget. A projekt szövegét és feltételeit a Claude (Anthropic) dolgozza fel. Ne írj be személyes vagy bizalmas adatot.',
        'KI nutzen. Claude (Anthropic) verarbeitet Projekttext und Kriterien. Keine persönlichen oder vertraulichen Daten eingeben.',
        'Use AI. Claude (Anthropic) processes the project text and criteria. Omit personal and confidential details.') : t('Kérek AI-segítséget. A projekt szövegét és a kereséshez megadott domaint az OpenAI dolgozza fel. Ne írj be bizalmas adatot.',
        'KI nutzen. OpenAI verarbeitet Projekttext und die zur Suche angegebene Domain. Keine vertraulichen Daten eingeben.',
        'Use AI. OpenAI processes the project text and any domain submitted for lookup. Omit confidential information.')) : ''}
        ${cfg.classic ? `<a href="${esc(cfg.classic)}">${t('Inkább a hagyományos űrlapot használom','Zum klassischen Formular','Use the standard form')}</a>` : ''}`;
}
function company() {
    return heading(t('Ismerjük meg a cégedet','Dein Unternehmen','About your company'),
        t('Ellenőrizd a szolgáltatást és add meg a megrendelő adatait. Ezeket a profilodhoz is felhasználjuk.',
        'Prüfe die Leistung und gib die Daten für dein Profil ein.','Review the service and fill in the buyer details for your profile.'))
        + select('service',label.service(),option('',t('Válassz szolgáltatást','Leistung auswählen','Select a service'),model.service) + choices.map(x=>option(x.id,serviceLabel(x),model.service)).join(''))
        + input('goal',null,'maxlength="500"')
        + input('website',t('Weboldal (opcionális)','Website (optional)','Website (optional)'),'placeholder="example.com" maxlength="190" autocomplete="url"')
        + (model.consent && cfg.ai === 'openai' ? button('lookup',t('Cégadatok keresése a weboldalról','Firmendaten über die Website suchen','Find company details on this website'),'kb-chip') : '')
        + (model.source ? `<a href="${esc(model.source)}" target="_blank" rel="noreferrer">${t('Ellenőrizd a forrást','Quelle überprüfen','Check source')} →</a>`:'')
        + `<div class="kb-grid">${input('company',null,'required maxlength="200" autocomplete="organization"')}
        ${input('employees',t('Saját céged létszáma','Eigene Mitarbeiterzahl','Your employee count'),'maxlength="40" placeholder="—"')}</div>
        ${input('industry',null,'list="kb-industries" maxlength="100"')}<datalist id="kb-industries">${cfg.industries.map(x=>option(x,x,null)).join('')}</datalist>`
        + area('description',t('Rövid bemutatkozás','Kurzbeschreibung','Company overview'),2,600)
        + (native ? `<small>${t('A bemutatkozás, az iparág és a létszám bekerül az ügynökségeknek szóló leírásba. Ne írj ide elérhetőséget.',
            'Kurzbeschreibung, Branche und Mitarbeiterzahl werden den Agenturen angezeigt. Keine Kontaktdaten eingeben.',
            'Agencies will see this overview, industry and employee count. Leave out contact details.')}</small>` : '');
}
function preferences() {
    const question = {
        ppc:t('Hol hirdetsz, mennyi a havi médiaköltésed?','Auf welchen Kanälen und mit welchem monatlichen Werbebudget?','Which channels and monthly ad spend?'),
        seo:t('Mely piacokon és keresésekben szeretnél előrelépni?','Welche Märkte und Suchbegriffe sind wichtig?','Which markets and search terms matter?'),
        web:t('Milyen funkciókat kell tudnia a weboldalnak?','Welche Funktionen braucht die Website?','Which features does the website need?')
    }[kind()] || t('Egyéb elvárások','Weitere Anforderungen','Other requirements');
    return heading(t('Kivel dolgoznál együtt?','Welche Agentur passt zu dir?','Who would you like to work with?'),
        t('A létszám és a város kötelező szűrő, ha megadod. Hagyd üresen, ha rugalmas vagy.',
        'Teamgröße und Stadt sind verbindliche Filter. Für eine offene Suche leer lassen.',
        'Team size and city are strict filters. Leave them blank if flexible.'))
        + `<div class="kb-grid">${list('budget',kind()==='ppc'?t('Havi kezelési díj','Monatliches Honorar','Monthly agency fee'):t('Szolgáltatási keret','Budget','Service budget'),budgets())}
        ${list('start',t('Kezdés','Beginn','Start'),starts())}
        ${input('min',t('Ügynökség · minimum fő','Team · mindestens','Minimum agency staff'),'min="1" max="1000000"','number')}
        ${input('max',t('Ügynökség · maximum fő','Team · höchstens','Maximum agency staff'),'min="1" max="1000000"','number')}</div>`
        + input('city',t('Ügynökség városa','Stadt der Agentur','Agency city'),'maxlength="100"')
        + area('details',question,3,500);
}


function review() {
    const matches = results.map(row => {
        const points = [row.fit!=null && row.fit+'% '+t('egyezés','Übereinstimmung','match'),serviceLabel(cfg.services[model.service]),row.city,row.team && row.team+' '+t('fő','Personen','staff'),row.industry,row.rating && '★ '+row.rating];
        return `<div class="kb-match"><label><input type="checkbox" name="agency" value="${row.id}" ${model.selection.includes(row.id)?'checked':''}>
        <span><strong>${esc(row.name)}</strong><small>${points.filter(Boolean).map(esc).join(' · ')}</small></span></label>
        <a target="_blank" rel="noreferrer" aria-label="${esc(row.name)}" href="${esc(row.link)}">→</a></div>`;
    }).join('');
    return heading(t('Nézd át az ajánlatkérésed','Prüfe deine Anfrage','Review your brief'),
        t('Minden szöveget módosíthatsz. Csak a kiválasztott ügynökségeknek szól a kérés. A szövegbe ne írj elérhetőséget.',
        'Alles ist bearbeitbar. Nur ausgewählte Agenturen erhalten die Anfrage. Keine Kontaktdaten im Text.',
        'Everything is editable. Only selected agencies are addressed. Leave contact details out of the brief.'))
        + `<details><summary>${t('Eredeti leírás','Originaltext','Original request')}</summary><p>${esc(model.request)}</p></details>`
        + input('title',null,'required minlength="5" maxlength="120"')
        + area('summary',t('Projektleírás','Projektbeschreibung','Project description'),4,4000,'required minlength="15"')
        + input('goal',null,'maxlength="500"')
        + (model.consent ? button('regenerate',t('Új szöveget kérek az eredeti leírásból','Text aus der Originalanfrage neu erstellen','Regenerate from the original request')) : '')
        + area('tasks',null,3,2000) + area('questions',null,3,2000)
        + `<p class="kb-note">${[model.budgetText,model.startText,model.city,model.details,
            ...(native ? [model.description,model.industry,model.employees && label.company()+' · '+model.employees+' '+t('fő','Personen','staff')] : [])
        ].filter(Boolean).map(esc).join(' · ')}</p>
        <h2>${t('Kiknek küldjük?','An wen senden?','Who should receive it?')}</h2>
        ${cfg.direct && !results.some(x=>x.direct)?`<p class="kb-note">${t('Az eredeti címzett nem felel meg a szűrőknek, vagy nem érhető el.','Die ursprüngliche Agentur ist nicht verfügbar oder passt nicht zu den Filtern.','The original recipient is unavailable or does not meet your criteria.')}</p>`:''}
        ${matches || `<p role="status">${t('Nincs igazolt találat. Lépj vissza, és módosítsd a feltételeket.','Keine passenden Agenturen. Passe die Kriterien an.','No verified matches. Go back to adjust the criteria.')}</p>`}
        <small>${native ? t('Legfeljebb '+native.limit+' ügynökséget választhatsz.','Wähle bis zu '+native.limit+' Agenturen aus.','Choose up to '+native.limit+' agencies.') : t('Legfeljebb 5 címzett. A közvetlen fogadásra nem jogosult cégeknél a Kompasz közvetíti a kérést.',
        'Bis zu 5 Empfänger. Kompasz vermittelt, falls eine Agentur keine direkte Zustellung hat.',
        'Up to 5 recipients. Kompasz relays requests for agencies without direct delivery.')}</small>`;
}
// Leave password handling, email verification, moderation and dispatch to the existing form.
function nativeDescription() {
    return [model.summary, model.tasks && label.tasks()+'\n'+model.tasks,
        model.questions && label.questions()+'\n'+model.questions, model.details,
        model.city && t('Város','Stadt','City')+' · '+model.city,
        (model.min || model.max) && t('Csapatméret','Teamgröße','Team size')+' · '+(model.min || 1)+'–'+(model.max || '∞'),
        model.description, model.industry, model.employees && t('Megrendelő létszáma','Mitarbeiterzahl','Buyer headcount')+' · '+model.employees
    ].filter(Boolean).join('\n\n').trim();
}
function nativeAccount(terms,privacy) {
    const guest = !cfg.user;
    const hidden = (name,value) => `<input type="hidden" name="kq_${name}" value="${esc(value)}">`;
    const fields = {
        nonce:native.nonce, mode:signIn?'login':'new', title:model.title, goal:model.goal,
        budget:'b'+(model.budget || 0), billing:kind()==='ppc'?'havi':'nemtudom',
        start:['rugalmas','azonnal','1ho','3ho'][model.start || 0], place:model.city?'helyi':'tavoli',
        website:model.website, lang:t('Magyar','Német','Angol'), 'services[]':model.service,
        company:model.company
    };
    const contact = heading(guest ? t('Megrendelői profil','Dein Kundenprofil','Your buyer profile') : t('Jóváhagyás','Freigabe','Confirm your request'),
        t('A nevedet és elérhetőségedet érdeklődés után adjuk át.','Kontaktdaten werden erst bei Interesse freigegeben.','Contact details are released only after an expression of interest.'))
        + `<p class="kb-note">${esc(model.company)} → ${results.filter(x=>model.selection.includes(x.id)).map(x=>esc(x.name)).join(', ')}</p>`
        + Object.entries(fields).map(([k,v])=>hidden(k,v)).join('')
        + `<textarea hidden name="kq_desc">${esc(nativeDescription())}</textarea>`
        + model.selection.map(id=>hidden('agencies[]',id)).join('')
        + '<input hidden name="kq_hp" autocomplete="off" tabindex="-1">'
        + (guest ? button('mode',signIn?t('Új profilt hozok létre','Neues Profil erstellen','Create a new profile'):t('Már van fiókom, belépek','Ich habe ein Konto · Anmelden','Already registered? Sign in')):'');
    if (!guest && !native.needsClient) return contact+`<p>${esc(cfg.user.name)} · ${esc(cfg.user.email)}</p>`;
    if (signIn) return contact + input('kq_login_email',label.email(),'required autocomplete="username"','email')
        + input('kq_login_pass',t('Jelszó','Passwort','Password'),'required autocomplete="current-password"','password');
    return contact + '<div class="kb-grid">'
        + (guest ? input('kq_name',label.name(),'required maxlength="120" autocomplete="name"')
            + input('kq_email',label.email(),'required autocomplete="email"','email'):'')
        + input('kq_phone',label.phone(),'required maxlength="40" autocomplete="tel"','tel')
        + input('kq_position',t('Beosztás','Position','Role'),'maxlength="80" autocomplete="organization-title"')+'</div>'
        + (guest ? input('kq_pass',t('Jelszó (legalább 10 karakter)','Passwort (mindestens 10 Zeichen)','Password (at least 10 characters)'),'required minlength="10" autocomplete="new-password"','password')
            + `<small>${t('Az első küldéshez erősítsd meg az e-mail-címedet a kapott levélben.','Bestätige vor dem ersten Versand deine E-Mail-Adresse über den Link in der E-Mail.','Verify your email via the link we send you before your first request goes out.')}</small>`:'')
        + check('kq_terms',t('Elfogadom a feltételeket és megismertem az adatkezelést.','Ich akzeptiere die Bedingungen und habe die Datenschutzhinweise gelesen.','I accept the terms and have read the privacy notice.')+` ${terms} · ${privacy}`,'required');
}
function account() {
    const guest = !cfg.user;
    const terms = `<a target="_blank" href="${esc(cfg.terms)}">${t('ÁSZF','AGB','Terms')}</a>`;
    const privacy = `<a target="_blank" href="${esc(cfg.privacy)}">${t('adatkezelési tájékoztató','Datenschutzerklärung','Privacy notice')}</a>`;
    if (native) return nativeAccount(terms,privacy);
    return heading(guest?t('Megrendelői profil','Dein Kundenprofil','Your buyer profile'):t('Jóváhagyás','Freigabe','Confirm your request'),
        t('A nevedet és elérhetőségedet érdeklődés után adjuk át.','Kontaktdaten werden erst bei Interesse freigegeben.','Contact details are released only after an expression of interest.'))
        + `<p class="kb-note">${esc(model.company)} → ${results.filter(x=>model.selection.includes(x.id)).map(x=>esc(x.name)).join(', ')}</p>`
        + (guest?button('login',t('Már van fiókom, belépek','Ich habe ein Konto · Anmelden','Already registered? Sign in')):'')
        + `<div class="kb-grid">${input('name',null,'required maxlength="120" autocomplete="name"')}
        ${input('email',null,`required autocomplete="email" ${guest?'':'readonly'}`,'email')}
        ${input('phone',null,'maxlength="40" autocomplete="tel"','tel')}
        ${input('position',t('Beosztás','Position','Role'),'maxlength="80" autocomplete="organization-title"')}</div>
        <input hidden name="fax" autocomplete="off" tabindex="-1">
        ${check('accepted',t('Elfogadom a feltételeket és megismertem az adatkezelést.','Ich akzeptiere die Bedingungen und habe die Datenschutzhinweise gelesen.','I accept the terms and have read the privacy notice.')+` ${terms} · ${privacy}`,'required')}
        ${guest && model.challenge ? input('code',t('Az e-mailben kapott kód · 10 percig érvényes','Code per E-Mail · 10 Minuten gültig','Email code · valid for 10 minutes'),'required pattern="[0-9]{6}" maxlength="6" inputmode="numeric" autocomplete="one-time-code"')+ button('resend',t('Új kódot kérek','Neuer Code','Resend code')):''}`;
}
function dashboard() {
    const statuses = {
        review:t('Közvetítés alatt','In Vermittlung','Awaiting relay'),
        sent:t('Elküldve','Gesendet','Sent'),failed:t('Sikertelen küldés','Versand fehlgeschlagen','Delivery failed'),
        interested:t('Érdeklődik','Interessiert','Interested')
    };
    return heading(t('Projektjeim','Meine Projekte','My projects'),esc(cfg.user.name)+' · '+esc(cfg.user.email))
        + `<p class="kb-note">${[cfg.user.profile.company,cfg.user.profile.website,cfg.user.profile.industry,cfg.user.profile.employees && cfg.user.profile.employees+' '+t('fő','Personen','staff')].filter(Boolean).map(esc).join(' · ')}</p>`+
        cfg.user.projects.map(p=>`<section class="kb-project"><small>${esc(p.date)}</small><h2>${esc(p.title)}</h2>
            ${Object.values(p.status || {}).map(row=>`<div class="kb-between"><span>${esc(row.name)}</span><strong>${esc(statuses[row.state])}</strong></div>`).join('')}
            <details><summary>${t('Projektleírás','Briefing','Brief')}</summary><p>${esc(p.body)}</p></details></section>`).join('')
        + `<div class="kb-between"><a href="${esc(cfg.password)}">${t('Jelszó beállítása','Passwort einrichten','Set password')}</a><a href="${esc(cfg.logout)}">${t('Kilépés','Abmelden','Sign out')}</a></div>`
        + `<a class="kb-primary" href="${esc(cfg.start)}">${t('Új ajánlatkérés','Neue Anfrage','New request')} →</a>`;
}
function interest() {
    return heading(t('Érdekel a projekt?','Interesse am Projekt?','Interested in this project?'),
        t('Jelezd az érdeklődésed a kapcsolattartó adatainak megtekintéséhez.',
        'Zeige Interesse, um die Kontaktdaten zu sehen.','Express interest to see the contact details.'))
        + (model.contact ? `<p>${Object.values(model.contact).filter(Boolean).map(esc).join('<br>')}</p>` : '');
}
function submitLabel() {
    if (step === 3) return t('Projekt összeállítása','Briefing erstellen','Build my brief');
    if (step === 4) return t('Véglegesítés','Weiter zur Freigabe','Finalize');
    if (step === 5 && native && signIn) return t('Belépés és küldés','Anmelden und senden','Sign in and send');
    if (step === 5) return cfg.user ? t('Ajánlatkérés elküldése','Anfrage senden','Send request')
        : native || model.challenge ? t('Profil létrehozása és küldés','Profil erstellen und senden','Create profile and send')
        : t('Megerősítő kódot kérek','Code anfordern','Email me a code');
    if (step === 7) return t('Érdekel a projekt','Interesse zeigen','Express interest');
    return t('Tovább','Weiter','Continue');
}
function render(focus=true) {
    document.documentElement.lang = lang;
    const names = [t('Projekt','Projekt','Project'),t('Céged','Firma','Company'),t('Elvárások','Kriterien','Criteria'),t('Áttekintés','Übersicht','Review')];
    const screens = [null,intro,company,preferences,review,account,dashboard,interest];
    const showSubmit = step < 6 && (step !== 4 || results.length) || step === 7 && !model.contact;
    el.innerHTML = `<header class="kb-top">
        <a class="kb-brand" href="${esc(cfg.home)}"><svg width="32" height="32" viewBox="0 0 32 32" fill="none" aria-hidden="true"><rect width="32" height="32" rx="9" fill="#121918"/><path d="M24 7 19 19 7 25l6-13Z" fill="#6FE0AE"/><path d="m24 7-5 12-6-7Z" fill="#fff"/><circle cx="16" cy="16" r="2" fill="#121918"/></svg>Kompasz</a>
        ${cfg.user && step<6?`<a href="${native ? esc(native.profile) : '#profile'}">${t('Projektjeim','Projekte','Projects')}</a>`:''}
        <select aria-label="${t('Nyelv','Sprache','Language')}" name="lang">${langs.map(l=>option(l,l.toUpperCase(),lang)).join('')}</select>
        </header>
        <div class="kb-wrap">
        ${step<=5?`<ol>${names.map((name,i)=>`<li ${step===i+1?'aria-current="step"':''} class="${i<step?'on':''}"><b>${i+1<step?'✓':i+1}</b>${name}</li>`).join('')}</ol>`:''}
        <form ${native && step===5 ? `method="post" action="${esc(native.action)}"` : ''}><fieldset><div class="kb-eyebrow"><span></span>${step===5 ? t('Profil','Profil','Profile') : t('Ajánlatkérés','Angebotsanfrage','Project brief')} · ${esc(market.country)}</div>
        ${screens[step]()}
        <div id="kb-feedback" role="status">${esc(hint)}</div>
        <div class="kb-actions">
        ${step>1 && step<=5 ? button('back','← '+t('Vissza','Zurück','Back')) : ''}
        ${showSubmit?`<button class="kb-primary" type="submit">${submitLabel()} <span>→</span></button>`:''}
        </div></fieldset></form>
        ${step<6 ? `<footer>${t('Ingyenes','Kostenlos','Free of charge')} · ${t('Küldés csak jóváhagyással','Versand nur nach Freigabe','Sent only with your approval')}</footer>`:''}
        </div>`;
    if (focus) { el.querySelector('h1').focus({preventScroll:true}); window.scrollTo(0,0); }
}


async function api(op,data) {
    const response = await fetch(cfg.ajax,{
        method:'POST', credentials:'same-origin', cache:'no-store',
        body:new URLSearchParams({action:'kompasz_brief',nonce:cfg.nonce,data:JSON.stringify({...data,lang,op})}),
        signal:AbortSignal.timeout(cfg.ai==='claude' ? 80000 : 35000)
    });
    const result = await response.json();
    if (!result.success) throw new Error(result.data || 'unavailable');
    return result.data;
}
function failure(code) {
    const messages = {
        expired:t('Lejárt a munkamenet vagy a hivatkozás. Frissítsd az oldalt.','Sitzung oder Link abgelaufen. Seite neu laden.','Session or link expired. Please reload.'),
        mail:t('Nem sikerült elküldeni a kódot. Próbáld újra később.','Versand fehlgeschlagen. Später erneut versuchen.','Unable to email the code. Try later.'),
        login:t('Ezzel a címmel lépj be a meglévő fiókodba.','Bitte mit diesem Konto anmelden.','Please sign into this account.'),
        code:t('Hibás vagy lejárt kód.','Ungültiger oder abgelaufener Code.','Incorrect or expired code.'),
        limit:t('Túl sok próbálkozás. Próbáld meg később.','Zu viele Versuche. Bitte später erneut versuchen.','Too many attempts. Try later.'),
        duplicate:t('Ezt a projektet már elküldted.','Anfrage bereits gesendet.','Already submitted.'),
        selection:t('Válassz legalább egy megfelelő ügynökséget az áttekintésben.','Bitte mindestens eine passende Agentur auswählen.','Select at least one matching agency in Review.'),
        invalid:t('Ellenőrizd a megadott adatokat.','Bitte Angaben prüfen.','Please check your details.')
    };
    return messages[code] || t('Nem sikerült a művelet. Próbáld újra.','Fehler. Bitte erneut versuchen.','Something went wrong. Try again.');
}
const fallback = ()=>t('AI-válasz nem érkezett. Kézzel folytathatod.','KI nicht verfügbar. Manuell fortfahren.','AI unavailable. Continue manually.');
function suggest(text) {
    const patterns = [
        [/google ads|ppc|adwords/i,/google-ads|ppc/],
        [/facebook|instagram|meta ads/i,/facebook|meta-ads|ppc/],
        [/ai seo|\bgeo\b/i,/ai-seo|ki-seo|seo/],
        [/\bseo\b|kereső|search rank|suchmaschine/i,/^seo|suchmaschinen/],
        [/shopify|webshop|onlineshop/i,/webshop|shop/],
        [/weboldal|website|honlap|webdesign/i,/weboldal|website|webdesign|^web-/],
        [/chatbot|agent|automatiz/i,/ai-agent|chatbot|automat|ki-automatisierung/],
        [/marketing/i,/online-marketing/]
    ];
    for (const [pattern, slug] of patterns) {
        if (pattern.test(text)) {
            const found = choices.find(x=>slug.test(x.slug));
            if (found) return found.id;
        }
    }
    return '';
}
async function analyse() {
    if (model.request.trim().length<15) throw new Error('invalid');
    if (lastInput !== model.request + String(model.consent)) {
        let response = {};
        if (model.consent) {
            try { response = await api('analyse',{consent:true,request:model.request}); }
            catch { hint = fallback(); }
        }
        if (!manual && langs.includes(response.language)) lang = response.language;
        if (!model.service) model.service = cfg.services[response.service]?.id || suggest(model.request);
        if (!model.goal) model.goal = response.goal?.slice(0,500) || '';
        if (!model.city) model.city = response.city?.slice(0,100) || '';
        if (!model.min && /^\d{1,6}$/.test(response.min)) model.min = response.min;
        lastInput = model.request + String(model.consent);
    }
    step=2;
}
async function lookup() {
    const row = await api('company',{website:model.website,consent:true}).catch(()=>null);
    if (!row) { hint=fallback(); return; }
    for (const key of ['company','industry','description','employees']) {
        if (!model[key]) model[key]=row[key].slice(0,key==='description'?600:key==='industry'?100:200);
    }
    model.source=row.source;
}
async function prepare(regenerate=false) {
    if (model.max && +model.min>+model.max) throw new Error('invalid');
    model.budgetText=budgets()[model.budget || 0];
    model.startText=starts()[model.start || 0];
    const {service,industry,request,goal,details,city,min,max,direct,budgetText,startText,consent} = model;
    const input={service,industry,request,goal,details,city,min,max,direct,budgetText,startText,consent};
    // Keep an edited brief and recipient choices when returning from an unchanged step.
    const hash=JSON.stringify({...input,employees:model.employees,lang});
    if (hash!==generatedFor || regenerate) {
        const needsBrief=consent && (regenerate || !generatedFor || !model.summary);
        const [rows, brief]=await Promise.all([
            api('matches',{service,industry,city,min,max,direct,employees:model.employees,budget:model.budget}),
            needsBrief ? api('write',input).catch(()=>{hint=fallback();return null;}) : null
        ]);
        if (regenerate && !brief) return;
        if (regenerate || !generatedFor || !model.summary) {
            model.title=(brief?.title || `${serviceLabel(cfg.services[service])} – ${goal || request}`).slice(0,120);
            model.summary=brief?.summary?.length>=15?brief.summary:request;
            model.tasks=brief?.tasks?.slice(0,2000) || '';
            model.questions=brief?.questions?.slice(0,2000) || t('Milyen hasonló referenciáitok vannak?\nMit tartalmaz a díj, és mikor tudtok kezdeni?',
                'Welche ähnlichen Referenzen gibt es?\nWas beinhaltet das Honorar und wann könnt ihr beginnen?',
                'Which similar projects have you delivered?\nWhat is included in your fee and when can you start?');
        } else {
            hint=t('Megőriztük a szerkesztett szöveget. Ellenőrizd a módosított feltételek alapján.',
                'Dein Text wurde beibehalten. Bitte mit den neuen Kriterien abgleichen.',
                'We kept your edited brief. Check it against your new criteria.');
        }
        results=rows;
        model.selection=rows.filter(row=>regenerate ? model.selection.includes(row.id) : row.direct).map(row=>row.id);
        generatedFor=hash;
    }
    step=4;
}
async function run(action) {
    if (busy) return;
    busy=true;
    hint='';
    const fieldset=el.querySelector('fieldset');
    fieldset.disabled=true;
    el.querySelector('[name="lang"]').disabled=true;
    el.querySelector('#kb-feedback').textContent=t('Feldolgozás…','Wird verarbeitet…','Working…');
    try {
        await action();
        render();
        if (model.challenge && step===5) el.querySelector('[name="code"]').focus();
    } catch (error) {
        fieldset.disabled=false;
        el.querySelector('[name="lang"]').disabled=false;
        el.querySelector('#kb-feedback').textContent=failure(error.message);
        el.querySelector('#kb-feedback').scrollIntoView({block:'nearest'});
    } finally {busy=false;}
}
async function getCode() {
    const data=await api('code',{email:model.email,fax:model.fax});
    model.challenge=data.challenge;
    model.code='';
}
async function advance() {
    switch (step) {
        case 1:return analyse();
        case 2:
            if (!model.company.trim() || (model.website && !/^(https?:\/\/)?[a-z0-9.-]+\.[a-z]{2,63}(\/.*)?$/i.test(model.website.trim()))) throw new Error('invalid');
            step=3;
            break;
        case 3:return prepare();
        case 4:
            if (!model.selection.length) throw new Error('selection');
            if (native && nativeDescription().length<100) {
                hint=t('Egészítsd ki a leírást legalább 100 karakterre.','Bitte mindestens 100 Zeichen angeben.','Please expand the description to at least 100 characters.');
                return;
            }
            step=5;
            break;
        case 5:
            if (!cfg.user && !model.challenge) return getCode();
            const result=await api('submit',model);
            location.replace(result.url);
            break;
        case 7:
            const [,project,agency,token]=location.hash.split('/');
            model.contact=await api('interest',{project,agency,token});
            break;
    }
}
el.addEventListener('submit',event=>{
    if (native && step===5) {
        const phone=event.target.elements.namedItem('kq_phone');
        if (phone && phone.value.replace(/\D/g,'').length<8) {
            event.preventDefault();
            el.querySelector('#kb-feedback').textContent=t('Adj meg legalább 8 számjegyet.','Mindestens 8 Ziffern eingeben.','Enter at least 8 digits.');
            phone.focus();
            return;
        }
        if (busy) event.preventDefault();
        busy=true;
        return;
    }
    event.preventDefault();
    run(advance);
});
el.addEventListener('input',event=>{
    const f=event.target;
    if (!f.name || f.name==='lang' || f.type==='password') return;
    if (f.name==='agency') {
        model.selection=[...el.querySelectorAll('input[name="agency"]:checked')].map(x=>Number(x.value));
        return;
    }
    model[f.name]=f.type==='checkbox'?f.checked:f.value;
    if (f.name==='request') el.querySelector('#kb-count').textContent=f.value.length+' / 4000';
    if (f.name==='website') {
        delete model.source;
        el.querySelector('a[rel="noreferrer"]')?.remove();
    }
    if (f.name==='email' && model.challenge) {
        delete model.challenge;
        delete model.code;
        const code=el.querySelector('[name="code"]');
        if (code) code.closest('label').remove();
        el.querySelector('[data-action="resend"]')?.remove();
        el.querySelector('button[type="submit"]').textContent=submitLabel()+' →';
    }
});
el.addEventListener('change',async event=>{
    const f=event.target;
    if (f.name==='lang') {
        manual=lang=f.value;
        save('localStorage','kbLanguage',lang);
        hint='';
        render(false);
    }
    if (f.id==='kb-file' && f.files[0]) {
        const file=f.files[0];
        if (file.size>16000 || !/\.(txt|md)$/i.test(file.name)) {hint=failure('invalid');render(false);return;}
        const value=[model.request,await file.text()].filter(Boolean).join('\n');
        if (value.length>4000) hint=t('Legfeljebb 4000 karakter.','Maximal 4000 Zeichen.','Maximum 4000 characters.');
        else model.request=value;
        render(false);
    }
});
el.addEventListener('click',event=>{
    const target=event.target.closest('button[data-action]');
    if (!target || busy) return;
    hint='';
    switch (target.dataset.action) {
        case 'example':
            model.request=[model.request,target.textContent].filter(Boolean).join(' ').slice(0,4000);
            render(false);
            el.querySelector('textarea').focus();
            break;
        case 'back':step--;render();break;
        case 'lookup':run(lookup);break;
        case 'regenerate':
            if (confirm(t('Lecseréljük a címet, a leírást, a feladatokat és a kérdéseket?', 'Titel, Beschreibung, Aufgaben und Fragen ersetzen?', 'Replace the title, summary, deliverables and questions?'))) run(()=>prepare(true));
            break;
        case 'resend':run(getCode);break;
        case 'mode':signIn=!signIn;render();break;
        case 'login':{
            const {code,challenge,email,name,phone,position,accepted,...draft}=model;
            save('sessionStorage',draftKey,JSON.stringify({draft,results,until:Date.now()+1800000}));
            location.assign(cfg.login);
            break;
        }
    }
});
window.addEventListener('hashchange',()=>location.reload());
render(false);

})();
