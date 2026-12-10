(function () {
  // Collect name + email, create the order and Polar checkout on our server,
  // then send the buyer to Polar's secure payment page. Polar returns them to success.php.
  var cfg = window.CHECKOUT;
  var form = document.getElementById('checkout-form');
  var btn = document.getElementById('pay-btn');
  var errBox = document.getElementById('pay-error');
  var btnLabel = btn.innerHTML;

  function showError(msg) {
    errBox.textContent = msg;
    errBox.classList.add('is-visible');
    btn.disabled = false;
    btn.innerHTML = btnLabel;
  }

  // Coming back with the browser's Back button can restore the page with the button still disabled.
  window.addEventListener('pageshow', function (ev) {
    if (ev.persisted) {
      btn.disabled = false;
      btn.innerHTML = btnLabel;
    }
  });

  form.addEventListener('submit', async function (ev) {
    ev.preventDefault();
    errBox.classList.remove('is-visible');

    var first = form.first_name.value.trim();
    var last = form.last_name.value.trim();
    var email = form.email.value.trim();
    if (!first || !last) return showError('Please enter your first and last name.');
    if (!email) { form.email.focus(); return showError('Email address is required.'); }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { form.email.focus(); return showError('Please enter a valid email address.'); }

    btn.disabled = true;
    btn.textContent = 'Preparing secure payment…';

    var res, data;
    try {
      var body = new FormData();
      body.append('name', first + ' ' + last);
      body.append('email', email);
      body.append('csrf', cfg.csrf);
      body.append('expected', cfg.amount);
      res = await fetch(cfg.createUrl, { method: 'POST', body: body, credentials: 'same-origin' });
      data = await res.json();
    } catch (e) {
      return showError('Could not start the payment. Please try again.');
    }
    if (!res.ok || !data.checkoutUrl) return showError(data.error || 'Could not start the payment.');

    btn.textContent = 'Redirecting to secure payment…';
    window.location.href = data.checkoutUrl;
  });
})();
