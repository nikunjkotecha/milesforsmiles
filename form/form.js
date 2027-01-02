'use strict';

const get = id => document.getElementById(id);
const form = get('registration');
const sections = [...form.querySelectorAll('[data-step]')];
const formatMoney = amount => `₹${amount.toLocaleString('en-IN')}`;
let step = 0;
let verified = '';
let settings = { open: false, fee: 300 };
let pending = false;
let challengeToken = '';
let widgetId;
let challengePassed = false;
let policyDocument;
let receiptEmail = '';

function loadTurnstile(siteKey) {
  const message = get('turnstile-status');
  const retry = get('turnstile-retry');
  get('bot-check').hidden = false;
  retry.onclick = () => loadTurnstile(siteKey);
  retry.hidden = true;
  challengeToken = '';
  if (widgetId !== undefined) {
    window.turnstile.remove(widgetId);
    widgetId = undefined;
  }
  message.textContent = 'Loading the security check…';
  const script = document.createElement('script');
  let active = true;
  const failed = () => {
    if (!active) return;
    active = false;
    clearTimeout(timer);
    script.remove();
    challengeToken = '';
    message.textContent = 'The security check could not load or complete.';
    retry.hidden = false;
  };
  const timer = setTimeout(failed, 20000);
  const render = () => {
    if (!active) return;
    try {
      // Dynamically loaded Turnstile scripts are ready to render at the load event.
      widgetId = window.turnstile.render('#turnstile', {
        sitekey: siteKey, action: 'family_registration', size: 'flexible', 'response-field': false,
        retry: 'never',
        callback: token => {
          if (!active) return;
          clearTimeout(timer);
          challengeToken = token;
          message.textContent = '';
        },
        'before-interactive-callback': () => {
          if (!active) return;
          clearTimeout(timer);
          message.textContent = '';
        },
        'expired-callback': () => { challengeToken = ''; },
        'error-callback': failed,
        'timeout-callback': failed,
        'unsupported-callback': failed,
      });
    } catch {
      failed();
    }
  };
  if (window.turnstile?.render) {
    render();
  } else {
    script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
    script.addEventListener('load', render, { once: true });
    script.addEventListener('error', failed, { once: true });
    document.head.append(script);
  }
}

function resetChallenge() {
  challengeToken = '';
  challengePassed = false;
  if (widgetId !== undefined) window.turnstile.reset(widgetId);
}

async function readPolicy(key) {
  const policy = get('policy-dialog');
  const content = get('policy-content');
  const title = get('policy-title');
  title.textContent = key === 'terms' ? 'Terms and copyright' : 'Privacy policy';
  content.textContent = 'Loading…';
  policy.showModal();
  title.focus();
  try {
    policyDocument ??= fetch('policy.html').then(response => {
      if (!response.ok) throw new Error('Policy unavailable');
      return response.text();
    }).then(html => new DOMParser().parseFromString(html, 'text/html'));
    const source = (await policyDocument).getElementById(key);
    if (!source) throw new Error('Policy unavailable');
    // Copy only the text from the policy headings and paragraphs.
    content.replaceChildren(...[...source.querySelectorAll('h2,h3,p')].map(item => {
      const tag = document.createElement(item.tagName === 'P' ? 'p' : 'h3');
      tag.textContent = item.textContent;
      return tag;
    }));
  } catch {
    policyDocument = undefined;
    content.textContent = 'Could not load this section. Close the dialog and try again.';
  }
}

document.querySelectorAll('[data-policy]').forEach(link => {
  link.addEventListener('click', event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    readPolicy(link.dataset.policy);
  });
});

const members = [];
let registered = [];
const dialog = get('participant-dialog');
const editor = get('participant-editor');
const fields = editor.elements;
let editing = -1;
const email = () => form.elements.email.value.trim().toLowerCase();

function showError(message = '') {
  get('error').textContent = message;
  get('error').hidden = !message;
}

async function call(action, data = {}, keepalive = false) {
  const body = data instanceof FormData ? data : new FormData();
  if (!(data instanceof FormData)) {
    for (const [key, value] of Object.entries(data)) body.set(key, value);
  }
  body.set('action', action);
  body.set('csrf', settings.csrf || '');
  const response = await fetch('api.php', { method: 'POST', body, cache: 'no-store', keepalive });
  const result = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(result.error || 'Please try again in a moment.');
  return result;
}

const draftFields = ['contactName','phone','email','referralChoice','referralSource','adultConfirmed','sameEmergencyContact','emergencyName','relationship',
  'emergencyPhone','upiReference','participation','waiver','firstAid','media','terms'];
let draftId = '';
let draftTimer;
let draftDirty = false;
let draftClosed = false;
let draftRevision = 0;

try {
  const storageKey = 'miles-form-tab';
  draftId = sessionStorage.getItem(storageKey) ?? '';
  if (!/^[0-9a-f]{32}$/.test(draftId)) {
    draftId = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
    sessionStorage.setItem(storageKey, draftId);
  }
} catch {
  draftId = '';
}

function queueDraft() {
  if (!draftId || draftClosed) return;
  draftDirty = true;
  clearTimeout(draftTimer);
  if (settings.csrf) draftTimer = setTimeout(saveDraft, 600);
}

async function saveDraft(leaving = false) {
  if (!draftDirty || !draftId || !settings.csrf || draftClosed) return;
  const fields = Object.fromEntries(draftFields.map(name => {
    const el = form.elements[name];
    return [name, el.type === 'checkbox' ? el.checked : el.value];
  }));
  draftRevision = Math.max(Date.now(), draftRevision + 1);
  const draft = JSON.stringify({ fields, members, step, revision: draftRevision });
  if (leaving && new TextEncoder().encode(draft).length > 48000) return;
  draftDirty = false;
  try {
    await call('saveDraft', { draftId, draft }, leaving === true);
    if (!draftClosed && !draftDirty) {
      get('draft-message').textContent = 'Progress saved in this tab’s session for up to one hour.';
      get('discard-draft').hidden = false;
    }
  } catch {
    if (!draftClosed) {
      draftDirty = true;
      get('draft-message').textContent = 'Progress could not be saved. Keep this tab open.';
    }
  }
}

async function restoreDraft() {
  if (!draftId || !settings.csrf) return;
  try {
    const { draft, verified: emailVerified, registered: existing } = await call('loadDraft', { draftId });
    if (!draft || draftDirty) return;
    for (const name of draftFields) {
      const el = form.elements[name];
      if (el.type === 'checkbox') el.checked = draft.fields[name] === true;
      else if (name === 'referralChoice' && draft.fields[name] === 'School WhatsApp group') el.value = 'CNS email / WhatsApp';
      else el.value = draft.fields[name] ?? '';
    }
    if (!Object.hasOwn(draft.fields, 'referralChoice') && draft.fields.referralSource) {
      form.elements.referralChoice.value = 'Other';
    }
    syncReferralChoice();
    syncEmergencyContact();
    members.splice(0, members.length, ...draft.members);
    if (emailVerified) {
      verified = email();
      showRegistered(existing);
      challengePassed = true;
      get('bot-check').hidden = true;
      get('otp-status').textContent = 'Email verified.';
    }
    step = emailVerified ? draft.step : 0;
    refreshParticipants();
    showStep(false);
    get('discard-draft').hidden = false;
    get('draft-message').textContent = draft.step > 0 && !emailVerified
      ? 'Progress restored. Verify your email again to continue.'
      : 'Progress restored. Reattach your payment screenshot if you selected one before refreshing.';
  } catch {
    get('draft-message').textContent = 'Saved progress could not be restored.';
  }
}

function syncEmergencyContact() {
  const same = form.elements.sameEmergencyContact.checked;
  const separate = get('separate-emergency-details');
  const copied = get('same-emergency-details');
  separate.hidden = same;
  for (const input of separate.querySelectorAll('input')) input.disabled = same;
  copied.hidden = !same;
  copied.textContent = same ? [form.elements.contactName.value.trim(), form.elements.phone.value.trim()].filter(Boolean).join(' · ') : '';
}

function syncReferralChoice() {
  const other = form.elements.referralChoice.value === 'Other';
  get('referral-other').hidden = !other;
  form.elements.referralSource.disabled = !other;
}

form.addEventListener('input', event => {
  if (event.target.name === 'referralChoice') syncReferralChoice();
  if (['sameEmergencyContact', 'contactName', 'phone'].includes(event.target.name)) syncEmergencyContact();
  if (draftFields.includes(event.target.name)) queueDraft();
});
window.addEventListener('pagehide', () => {
  clearTimeout(draftTimer);
  if (draftDirty) saveDraft(true);
});
get('discard-draft').addEventListener('click', async () => {
  draftClosed = true;
  clearTimeout(draftTimer);
  try {
    await call('clearDraft', { draftId });
    sessionStorage.removeItem('miles-form-tab');
    location.reload();
  } catch {
    draftClosed = false;
    get('draft-message').textContent = 'Could not discard saved progress. Try again.';
  }
});

const earlyYearsGrades = ['nursery', 'lkg', 'ukg'];
const isEarlyYears = member => member.participantType === 'child' && earlyYearsGrades.includes(member.grade);

get('copy-upi')?.addEventListener('click', async () => {
  const upiId = get('upi-id');
  const status = get('copy-upi-status');
  status.textContent = '';
  try {
    await navigator.clipboard.writeText(upiId.textContent);
    status.textContent = 'UPI ID copied.';
  } catch {
    status.textContent = 'Touch and hold or select the UPI ID to copy it.';
  }
});

function updateTotal() {
  const count = members.length;
  const amount = count * settings.fee;
  get('fee-detail').textContent = `${count} ${count === 1 ? 'participant' : 'participants'} × ${formatMoney(settings.fee)}`;
  get('total').textContent = formatMoney(amount);
  if (settings.open) {
    const upiId = get('upi-id');
    get('payee').textContent = upiId ? `Pay to: ${settings.payee}` : `Pay to: ${settings.payee} · UPI ID: ${settings.upi}`;
    if (upiId) upiId.textContent = settings.upi;
  }
}

const schoolGrades = [['nursery', 'Pre-school / Nursery'], ['lkg', 'LKG'], ['ukg', 'UKG']];
for (let grade = 1; grade <= 12; grade++) schoolGrades.push([String(grade), `Grade ${grade}`]);

fields.grade.replaceChildren(new Option('Choose one', ''), ...schoolGrades.map(([value, label]) => new Option(label, value)));

function editorOptions() {
  const adult = fields.participantType.value === 'adult';
  const child = fields.participantType.value === 'child';
  if (!child) fields.grade.value = '';
  const school = child && fields.grade.value !== '';
  get('early-years-note').hidden = !isEarlyYears({ participantType: fields.participantType.value, grade: fields.grade.value });
  const routeReady = adult || school;
  const eligibleForThree = adult || Number(fields.grade.value) >= 3;
  for (const [id, field, show] of [['grade-field', fields.grade, child], ['distance-field', fields.distance, routeReady]]) {
    get(id).hidden = !show;
    field.disabled = !show;
    field.required = show;
  }
  get('cns-field').hidden = !school;
  fields.cns.disabled = !school;
  if (!child) fields.cns.checked = false;
  const previousDistance = fields.distance.value;
  const distances = [['', 'Choose one'], ['1', '1 km'], ['2', '2 km']];
  if (eligibleForThree) distances.push(['3', '3 km']);
  fields.distance.replaceChildren(...distances.map(([value, label]) => new Option(label, value)));
  fields.distance.value = distances.some(([value]) => value === previousDistance) ? previousDistance : '';
  get('distance-hint').textContent = eligibleForThree ? '' : '3 km is available from Grade 3 and for adults.';
}

function openEditor(index = -1) {
  editing = index;
  editor.reset();
  fields.name.setCustomValidity('');
  get('participant-dialog-title').textContent = index < 0 ? 'Add participant' : 'Edit participant';
  const member = members[index];
  if (member) {
    fields.name.value = member.name;
    fields.participantType.value = member.participantType;
    fields.bloodGroup.value = member.bloodGroup ?? '';
    fields.health.value = member.health;
  }
  editorOptions();
  if (member) {
    fields.grade.value = member.grade;
    editorOptions();
    fields.cns.checked = member.cns === 'yes';
    fields.distance.value = member.distance;
  }
  dialog.showModal();
}

function showRegistered(existing = []) {
  registered = existing;
  const rows = registered.map(member => {
    const row = document.createElement('li');
    const name = document.createElement('strong');
    const details = document.createElement('small');
    name.textContent = member.name;
    details.textContent = `${member.distanceKm} km · ${member.reference}`;
    row.append(name, details);
    return row;
  });
  get('registered-members').replaceChildren(...rows);
  get('registered-summary').hidden = !rows.length;
  const payments = get('registered-payments');
  if (!payments) return;
  const editable = new Set(registered.filter(member => member.canReplaceProof).map(member => member.reference));
  payments.replaceChildren(...Array.from(editable, reference => {
    const row = document.createElement('p');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'secondary';
    button.textContent = `Replace screenshot for ${reference}`;
    button.addEventListener('click', () => {
      const editor = get('replacement-form');
      editor.reset();
      get('replacement-reference').textContent = reference;
      get('replacement-error').hidden = true;
      get('paste-replacement-status').textContent = '';
      get('replacement-dialog').showModal();
    });
    row.append(button);
    return row;
  }));
}

const nameKey = name => name.trim().replace(/\s+/g, ' ').toLowerCase();

function duplicateMember(member, ignoreIndex = -1) {
  const name = nameKey(member.name);
  return registered.some(person => nameKey(person.name) === name) ||
    members.some((person, index) => index !== ignoreIndex && nameKey(person.name) === name);
}

function refreshParticipants() {
  const list = get('participants');
  list.replaceChildren();
  members.forEach((member, index) => {
    const item = document.createElement('li');
    const summary = document.createElement('div');
    const name = document.createElement('strong');
    const details = document.createElement('small');
    name.textContent = member.name;
    const category = member.participantType === 'adult' ? 'Adult' : schoolGrades.find(([value]) => value === member.grade)?.[1];
    details.textContent = [category, `${member.distance} km`, member.bloodGroup && `Blood group ${member.bloodGroup}`]
      .filter(Boolean).join(' · ');
    summary.append(name, details);
    const actions = document.createElement('div');
    actions.className = 'participant-actions';
    for (const label of ['Edit', 'Remove']) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'secondary';
      button.textContent = label;
      button.setAttribute('aria-label', `${label} ${member.name}`);
      button.addEventListener('click', () => {
        if (label === 'Edit') openEditor(index);
        else {
          members.splice(index, 1);
          refreshParticipants();
          queueDraft();
          get('add').focus();
        }
      });
      actions.append(button);
    }
    item.append(summary, actions);
    list.append(item);
  });
  get('add').disabled = members.length >= 100;
  updateTotal();
}

fields.name.addEventListener('input', () => fields.name.setCustomValidity(''));
fields.participantType.addEventListener('change', editorOptions);
fields.grade.addEventListener('change', editorOptions);
get('cancel-member').addEventListener('click', () => dialog.close());
editor.addEventListener('submit', event => {
  event.preventDefault();
  const member = Object.fromEntries(['name','participantType','grade','distance','bloodGroup','health'].map(key => [key, fields[key].value.trim()]));
  member.cns = member.participantType === 'child' ? (fields.cns.checked ? 'yes' : 'no') : '';
  if (!member.name) {
    fields.name.value = '';
    fields.name.reportValidity();
    return;
  }
  if (duplicateMember(member, editing)) {
    fields.name.setCustomValidity('This name is already listed or registered under this email.');
    fields.name.reportValidity();
    return;
  }
  if (editing < 0) members.push(member);
  else members[editing] = member;
  dialog.close();
  refreshParticipants();
  queueDraft();
  get('add').focus();
});

function showStep(focus = true) {
  sections.forEach((section, index) => { section.hidden = index !== step; });
  [...get('steps').children].forEach((item, index) => {
    if (index === step) item.setAttribute('aria-current', 'step');
    else item.removeAttribute('aria-current');
  });
  get('back').hidden = step === 0;
  get('next').hidden = step === sections.length - 1;
  get('submit').hidden = !get('next').hidden;
  showError();
  if (focus) {
    sections[step].querySelector('h2').focus();
    queueDraft();
  }
}

function validStep() {
  const fields = [...sections[step].querySelectorAll('input,select,textarea')];
  for (const field of fields) {
    if (field.id === 'code') continue;
    if (field.type === 'tel') {
      const digits = field.value.replace(/[ ().-]/g, '');
      const primary = field.name === 'phone';
      const valid = primary ? /^(?:\+91)?[0-9]{10}$/.test(digits) : /^\+?[0-9]{7,15}$/.test(digits);
      field.setCustomValidity(field.value && !valid
        ? (primary ? 'Enter a 10-digit mobile number, for example 98765 43210.' : 'Enter a valid phone number.')
        : '');
    }
    if (field.required && field.type === 'text' && !field.value.trim()) field.value = '';
    if (!field.reportValidity()) return false;
  }
  return true;
}

form.querySelectorAll('input[type="tel"]').forEach(field => {
  field.addEventListener('input', () => field.setCustomValidity(''));
});

function advance() {
  step++;
  get('next').textContent = 'Continue';
  showStep();
}

async function runOtp(action) {
  if (pending || !settings.otp || !validStep()) return;
  const code = get('code');
  const message = get('otp-status');
  if (action === 'send' && !challengePassed && !challengeToken) {
    message.textContent = 'Complete the security check before continuing.';
    return;
  }
  if (action === 'verify' && !/^[0-9]{6}$/.test(code.value)) {
    message.textContent = 'Enter the six-digit code from your email.';
    code.focus();
    return;
  }
  pending = true;
  const targetEmail = email();
  get('send').disabled = get('next').disabled = true;
  message.textContent = action === 'send' ? 'Sending code…' : 'Verifying code…';
  try {
    const result = await call(action, { email: targetEmail, code: code.value, turnstile: challengeToken });
    if (targetEmail !== email()) {
      resetChallenge();
      return;
    }
    if (action === 'send') {
      challengePassed = true;
      challengeToken = '';
      verified = '';
      get('code-fields').hidden = false;
      get('next').textContent = 'Verify and continue';
      code.value = '';
      message.textContent = 'Code sent. It expires in 10 minutes.';
      code.focus();
    } else {
      verified = targetEmail;
      showRegistered(result.registered);
      get('code-fields').hidden = true;
      message.textContent = 'Email verified.';
      advance();
    }
  } catch (error) {
    if (action === 'send') resetChallenge();
    message.textContent = error.message;
  } finally {
    pending = false;
    get('send').disabled = get('next').disabled = false;
  }
}

get('send').addEventListener('click', () => runOtp('send'));
get('code').addEventListener('keydown', event => {
  if (event.key === 'Enter' && !get('code-fields').hidden) {
    event.preventDefault();
    get('next').click();
  }
});
form.elements.email.addEventListener('input', () => {
  verified = '';
  showRegistered();
  if (challengePassed) {
    get('bot-check').hidden = false;
    resetChallenge();
  }
  get('code-fields').hidden = true;
  get('next').textContent = 'Continue';
  if (settings.otp) get('otp-status').textContent = '';
});
get('add').addEventListener('click', () => openEditor());
get('back').addEventListener('click', () => { step--; showStep(); });
get('next').addEventListener('click', async () => {
  if (pending) return;
  showError();
  if (!validStep()) return;
  if (step === 0 && settings.otp && verified !== email()) {
    await runOtp(get('code-fields').hidden ? 'send' : 'verify');
    return;
  }
  if (step === 0 && settings.turnstileSiteKey && !challengePassed) {
    if (!challengeToken) {
      showError('Complete the security check to continue.');
      return;
    }
    const checkedEmail = email();
    pending = true;
    get('next').disabled = true;
    try {
      await call('challenge', { email: checkedEmail, turnstile: challengeToken });
      if (checkedEmail !== email()) {
        resetChallenge();
        return;
      }
      challengePassed = true;
      challengeToken = '';
    } catch (error) {
      resetChallenge();
      showError(error.message);
      return;
    } finally {
      pending = false;
      get('next').disabled = false;
    }
  }
  if (step === 1 && members.length === 0) {
    showError('Add at least one participant to continue.');
    get('add').focus();
    return;
  }
  if (step === 1 && members.some(member => isEarlyYears(member) && !members.some(adult =>
    adult.participantType === 'adult' && adult.distance === member.distance))) {
    showError('Add an accompanying parent or guardian for each early years distance before continuing.');
    return;
  }
  if (step === 1 && members.some((member, index) => duplicateMember(member, index))) {
    showError('Remove participants who are already listed or registered under this email before continuing.');
    return;
  }
  advance();
});

function showReceiptEmailStatus(sent) {
  get('receipt-email-status').textContent = sent
    ? 'We sent a confirmation email with your registration number.'
    : 'Your registration is saved. The confirmation email could not be sent yet. You can retry in 30 seconds.';
  get('retry-receipt').hidden = sent;
}

get('retry-receipt').addEventListener('click', async () => {
  const retry = get('retry-receipt');
  retry.disabled = true;
  try {
    const result = await call('receipt', { email: receiptEmail });
    showReceiptEmailStatus(result.emailSent);
  } catch (error) {
    get('receipt-email-status').textContent = error.message;
  } finally {
    retry.disabled = false;
  }
});

function showSubmittedAnswers(body) {
  const answer = key => String(body.get(key) ?? '').trim();
  const checked = key => body.has(key) ? 'Yes' : 'No';
  const group = (title, rows) => {
    const section = document.createElement('section');
    const heading = document.createElement('h3');
    heading.textContent = title;
    const list = document.createElement('dl');
    for (const [label, value] of rows) {
      const term = document.createElement('dt');
      term.textContent = label;
      const description = document.createElement('dd');
      description.textContent = value || 'Not provided';
      list.append(term, description);
    }
    section.append(heading, list);
    return section;
  };
  const participants = JSON.parse(answer('participants'));
  const sections = [
    group('Primary contact', [
      ['Full name', answer('contactName')], ['Mobile number', answer('phone')],
      ['Email address', answer('email')], ['Confirmed 18 or older', checked('adultConfirmed')],
    ]),
    ...participants.map((member, index) => {
      const isChild = member.participantType === 'child';
      const rows = [['Participant type', isChild ? 'Child' : 'Adult']];
      if (isChild) {
        rows.push(['School grade', schoolGrades.find(([value]) => value === member.grade)?.[1] ?? member.grade],
          ['CNS student', member.cns === 'yes' ? 'Yes' : 'No']);
      }
      rows.push(['Route distance', `${member.distance} km`]);
      if (member.bloodGroup) rows.push(['Blood group', member.bloodGroup]);
      rows.push(['Health and safety notes', member.health]);
      return group(`Participant ${index + 1} · ${member.name}`, rows);
    }),
    group('Emergency contact', [
      ['Name', answer('emergencyName')], ['Relationship', answer('relationship')],
      ['Phone', answer('emergencyPhone')],
    ]),
    group('Permissions and payment', [
      ['Participation and parent or guardian permission', checked('participation')],
      ['Fitness and risk acknowledgement', checked('waiver')],
      ['First aid authorisation', checked('firstAid')],
      ['Photo and video permission', answer('media') === 'yes' ? 'Yes' : 'No'],
      ['Terms and privacy policy acknowledged', checked('terms')],
      ['UPI transaction reference', answer('upiReference')],
      ['Payment screenshot received', body.get('payment')?.name ?? ''],
    ]),
  ];
  get('submitted-sections').replaceChildren(...sections);
}

const maxScreenshotBytes = 20 * 1024 * 1024;

const screenshotTypes = new Map([
  ['image/jpeg', 'jpg'],
  ['image/png', 'png'],
  ['image/webp', 'webp']
]);

function attachPaymentScreenshot(image, paymentInput, pasteStatus) {
  const extension = screenshotTypes.get(image.type);
  if (!extension || !image.size) {
    pasteStatus.textContent = 'Paste a JPG, PNG or WebP screenshot.';
    return;
  }
  if (image.size > maxScreenshotBytes) {
    pasteStatus.textContent = 'Choose a screenshot no larger than 20 MB.';
    return;
  }
  const transfer = new DataTransfer();
  transfer.items.add(new File([image], 'payment-screenshot.' + extension, { type: image.type }));
  paymentInput.files = transfer.files;
  pasteStatus.textContent = 'Payment screenshot attached.';
}

function setupPaymentPaste(container, pastePayment, pasteStatus) {
  if (!container || !pastePayment || typeof DataTransfer !== 'function') return;
  const paymentInput = container.querySelector('input[type=file]');
  paymentInput.addEventListener('change', () => { pasteStatus.textContent = ''; });
  container.addEventListener('paste', event => {
    const image = Array.from(event.clipboardData?.files ?? []).find(file => file.type.startsWith('image/'));
    if (!image) return;
    event.preventDefault();
    attachPaymentScreenshot(image, paymentInput, pasteStatus);
  });
  if (navigator.clipboard?.read) {
    pastePayment.hidden = false;
    pastePayment.addEventListener('click', async () => {
      pasteStatus.textContent = '';
      try {
        const items = await navigator.clipboard.read();
        for (const item of items) {
          const type = item.types.find(type => screenshotTypes.has(type));
          if (!type) continue;
          attachPaymentScreenshot(await item.getType(type), paymentInput, pasteStatus);
          return;
        }
        pasteStatus.textContent = 'Copy a screenshot first, then try again.';
      } catch {
        pasteStatus.textContent = 'Clipboard access is unavailable. Choose the screenshot with the file picker.';
      }
    });
  }
}

setupPaymentPaste(get('payment-proof'), get('paste-payment'), get('paste-payment-status'));
setupPaymentPaste(get('replacement-proof'), get('paste-replacement'), get('paste-replacement-status'));

const replacementForm = get('replacement-form');
const replacementDialog = get('replacement-dialog');
get('cancel-replacement')?.addEventListener('click', () => replacementDialog.close());
replacementDialog?.addEventListener('cancel', event => {
  if (get('save-replacement').disabled) event.preventDefault();
});
replacementForm?.addEventListener('submit', async event => {
  event.preventDefault();
  const save = get('save-replacement');
  if (save.disabled) return;
  const error = get('replacement-error');
  const cancel = get('cancel-replacement');
  const body = new FormData(replacementForm);
  const reference = get('replacement-reference').textContent;
  if (body.get('payment').size > maxScreenshotBytes) {
    error.textContent = 'Choose a screenshot no larger than 20 MB.';
    error.hidden = false;
    return;
  }
  body.set('email', email());
  body.set('reference', reference);
  error.hidden = true;
  save.disabled = cancel.disabled = true;
  try {
    const result = await call('replaceProof', body);
    replacementForm.reset();
    replacementDialog.close();
    const message = get('replacement-result');
    if (result.changed) {
      message.textContent = result.emailSent
        ? `Screenshot updated for ${reference}. We emailed you a copy.`
        : `Screenshot updated for ${reference}. The confirmation email could not be sent.`;
    } else {
      message.textContent = `This screenshot is already on file for ${reference}.`;
    }
  } catch (failure) {
    error.textContent = failure.message;
    error.hidden = false;
  } finally {
    save.disabled = cancel.disabled = false;
  }
});

form.addEventListener('submit', async event => {
  event.preventDefault();
  if (!settings.open || pending || step !== sections.length - 1 || !validStep()) return;
  const body = new FormData(form);
  if (form.elements.sameEmergencyContact.checked) {
    body.set('emergencyName', form.elements.contactName.value.trim());
    body.set('emergencyPhone', form.elements.phone.value.trim());
  }
  body.set('media', form.elements.media.checked ? 'yes' : 'no');
  body.set('participants', JSON.stringify(members));
  body.set('draftId', draftId);
  if (body.get('payment').size > maxScreenshotBytes) {
    showError('Choose a screenshot no larger than 20 MB.');
    return;
  }
  pending = true;
  get('submit').disabled = true;
  showError();
  try {
    const result = await call('register', body);
    draftClosed = true;
    clearTimeout(draftTimer);
    try { sessionStorage.removeItem('miles-form-tab'); } catch {}
    get('discard-draft').hidden = true;
    get('draft-message').textContent = '';
    receiptEmail = String(body.get('email')).trim().toLowerCase();
    showSubmittedAnswers(body);
    form.reset();
    form.hidden = true;
    get('steps').hidden = true;
    get('receipt').textContent = result.reference;
    get('receipt-amount').textContent = `Total submitted for review: ${formatMoney(result.amount)}.`;
    showReceiptEmailStatus(result.emailSent);
    get('success').hidden = false;
    get('success').querySelector('h2').focus();
  } catch (error) {
    showError(error.message);
  } finally {
    pending = false;
    get('submit').disabled = false;
  }
});

syncReferralChoice();
syncEmergencyContact();
refreshParticipants();
showStep(false);
fetch('api.php', { cache: 'no-store' }).then(response => {
  if (!response.ok) throw new Error('Registration unavailable');
  return response.json();
}).then(async status => {
  settings = status;
  if (status.turnstileSiteKey) loadTurnstile(status.turnstileSiteKey);
  if (!status.open) {
    showError('Registration is currently closed.');
    return;
  }
  await restoreDraft();
  get('next').disabled = false;
  if (draftDirty) queueDraft();
  get('verification').hidden = false;
  get('payment-live').hidden = false;
  get('submit').disabled = false;
  get('payment-instructions').hidden = false;
  if (status.qr) {
    get('qr').src = status.qr;
    get('qr').hidden = false;
  }
  updateTotal();
}).catch(() => {
  showError('Registration is unavailable right now. Please try again later.');
});
