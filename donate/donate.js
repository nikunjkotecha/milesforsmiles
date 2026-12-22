'use strict';

const get = id => document.getElementById(id);
const form = get('donation');
const sections = [...form.querySelectorAll('[data-step]')];
const markers = [...document.querySelectorAll('ol li')];
const status = get('status');
const { amount, code, proof } = form.elements;
const currency = new Intl.NumberFormat('en-IN', {style: 'currency', currency: 'INR'});
const acceptedImages = ['image/jpeg', 'image/png', 'image/webp'];
let csrf;
let widget;
let token = '';
let step = 0;
let pending = false;

function showStep(next, focus = true) {
  step = next;
  sections.forEach((section, index) => {
    section.hidden = step !== index;
    section.querySelectorAll('input').forEach(input => { input.disabled = section.hidden; });
    if (step === index) markers[index].setAttribute('aria-current', 'step');
    else markers[index].removeAttribute('aria-current');
  });
  if (step === 2) get('amount-display').textContent = currency.format(Number(amount.value));
  if (focus) sections[step].querySelector('h2').focus();
}

async function call(action, body) {
  body.set('action', action);
  body.set('csrf', csrf);
  body.set('email', form.elements.email.value);
  const response = await fetch('api.php', {method: 'POST', body, cache: 'no-store'});
  const result = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(result.error || 'The donation form is temporarily unavailable.');
  return result;
}

function loadTurnstile(sitekey) {
  const script = document.createElement('script');
  script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
  script.onload = () => {
    widget = window.turnstile.render('#donation-check', {
      sitekey, action: 'family_registration', size: 'flexible', 'response-field': false,
      callback: value => { token = value; },
      'expired-callback': () => { token = ''; },
      'error-callback': () => { token = ''; status.textContent = 'The security check failed. Refresh the page to try again.'; }
    });
  };
  script.onerror = () => { status.textContent = 'The security check could not load. Refresh the page to try again.'; };
  document.head.append(script);
}

for (const button of form.querySelectorAll('[data-back]')) {
  button.addEventListener('click', () => {
    if (pending) return;
    status.textContent = '';
    showStep(0);
  });
}

get('copy-upi').addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(get('upi').textContent);
    status.textContent = 'UPI ID copied.';
  } catch {
    status.textContent = 'Select and copy the UPI ID shown on the form.';
  }
});

form.addEventListener('submit', async event => {
  event.preventDefault();
  if (pending) return;
  status.textContent = '';
  if (step === 0 && Number(amount.value) <= 0) {
    status.textContent = 'Enter a donation amount greater than zero.';
    amount.focus();
    return;
  }
  if (step === 0 && !token) {
    status.textContent = 'Complete the security check to get your code.';
    return;
  }
  const screenshot = proof.files[0];
  if (step === 2 && (!screenshot || !acceptedImages.includes(screenshot.type) || screenshot.size > 4 * 1024 * 1024)) {
    status.textContent = 'Choose a JPG, PNG or WebP image up to 4 MB.';
    proof.focus();
    return;
  }
  const currentStep = step;
  pending = true;
  const button = event.submitter;
  if (button) button.disabled = true;
  try {
    if (step === 0) {
      await call('send', new URLSearchParams({turnstile: token}));
      code.value = '';
      showStep(1);
    } else if (step === 1) {
      const details = await call('verify', new URLSearchParams({code: code.value}));
      get('payee').textContent = details.payee;
      get('upi').textContent = details.upi;
      get('qr').src = details.qr;
      showStep(2);
    } else {
      const data = new FormData(form);
      for (const name of ['name', 'phone', 'amount']) data.set(name, form.elements[name].value);
      const result = await call('submit', data);
      form.reset();
      form.hidden = true;
      get('donation-reference').textContent = result.reference;
      get('email-result').textContent = result.emailSent ? 'An acknowledgement was sent to your email.' :
        'The email acknowledgement could not be sent. Keep your donation reference.';
      const acknowledgement = get('acknowledgement');
      acknowledgement.hidden = false;
      acknowledgement.querySelector('h2').focus();
    }
  } catch (error) {
    status.textContent = error.message;
    status.scrollIntoView({block: 'nearest'});
  } finally {
    if (currentStep === 0) {
      token = '';
      if (widget !== undefined) window.turnstile.reset(widget);
    }
    pending = false;
    if (button) button.disabled = false;
  }
});

async function init() {
  try {
    const response = await fetch('api.php', {cache: 'no-store'});
    if (!response.ok) throw new Error();
    const settings = await response.json();
    csrf = settings.csrf;
    loadTurnstile(settings.turnstileSiteKey);
    showStep(0, false);
    form.hidden = false;
  } catch {
    status.textContent = 'The donation form is temporarily unavailable. Please try again.';
  }
}

init();
