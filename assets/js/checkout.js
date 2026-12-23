(function () {
  // Step 1: collect name + email and create the order on our server (create-payment.php).
  // Step 2 depends on the gateway chosen in Admin → Payments:
  //   paddle  — open Paddle's inline checkout for the transaction inside #paddle-checkout;
  //   polar   — send the buyer to Polar's payment page (it returns them to their order page);
  //   gumroad — open Gumroad's checkout in a new tab and show the order page here, which updates once paid
  //             (Gumroad does not send buyers back to the site).
  var cfg = window.CHECKOUT;
  var form = document.getElementById('checkout-form');
  var btn = document.getElementById('pay-btn');
  var errBox = document.getElementById('pay-error');
  var step = document.getElementById('paddle-step');
  var who = document.getElementById('paddle-who');
  var btnLabel = btn.innerHTML;
  var successUrl = null;
  var loadTimer = null;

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

  // ---- Paddle inline checkout ----
  function showForm() {
    clearTimeout(loadTimer);
    try { if (window.Paddle) Paddle.Checkout.close(); } catch (e) {}
    step.hidden = true;
    form.hidden = false;
    btn.disabled = false;
    btn.innerHTML = btnLabel;
  }

  // The payment form couldn't open: explain why and let the buyer try again.
  function checkoutFailed(msg) {
    clearTimeout(loadTimer);
    showForm();
    showError(msg);
  }

  if (cfg.gateway === 'paddle') {
    if (!window.Paddle) {
      showError('The payment system could not be loaded. Please disable any ad/script blocker for this site and refresh the page.');
      btn.disabled = true;
      return;
    }
    if (cfg.sandbox) Paddle.Environment.set('sandbox');
    Paddle.Initialize({
      token: cfg.clientToken,
      eventCallback: function (ev) {
        if (ev.name === 'checkout.loaded') {
          clearTimeout(loadTimer);
        } else if (ev.name === 'checkout.completed' && successUrl) {
          window.location.href = successUrl;
        } else if (ev.name === 'checkout.error') {
          var d = ev.data || ev.error || {};
          checkoutFailed('Payment form error: ' + ((d.error && d.error.detail) || d.detail || d.message || 'the checkout could not be opened.') + ' Please try again.');
        }
      }
    });
    document.getElementById('edit-details').addEventListener('click', showForm);
  }

  function openPaddle(data, first, last, email) {
    successUrl = data.successUrl;
    form.hidden = true;
    step.hidden = false;
    who.textContent = first + ' ' + last + ' · ' + email;
    loadTimer = setTimeout(function () {
      checkoutFailed('The payment form did not load. Please check your connection, disable any ad/script blocker and try again.');
    }, 15000);
    Paddle.Checkout.open({
      transactionId: data.transactionId,
      settings: {
        displayMode: 'inline',
        frameTarget: 'hb-paddle-checkout', // must not be "paddle-frame": Paddle removes elements with that class
        frameInitialHeight: 450,
        frameStyle: 'width: 100%; min-width: 286px; background-color: transparent; border: none;',
        variant: 'one-page',
        allowedPaymentMethods: ['card'],
        allowLogout: false,
        showAddDiscounts: false,
        successUrl: data.successUrl
      }
    });
  }

  form.addEventListener('submit', async function (ev) {
    ev.preventDefault();
    errBox.classList.remove('is-visible');

    var first = form.first_name.value.trim();
    var last = form.last_name.value.trim();
    var email = form.email.value.trim();
    if (!first || !last) return showError('Please enter your first and last name.');
    if (!email) { form.email.focus(); return showError('Email address is required.'); }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { form.email.focus(); return showError('Please enter a valid email address.'); }

    // Gumroad opens in a new tab. Open it now, while the click still counts, or the browser blocks it as a pop-up.
    var payTab = null;
    if (cfg.gateway === 'gumroad') {
      try { payTab = window.open('', '_blank'); } catch (e) { payTab = null; }
    }
    function closePayTab() { try { if (payTab) payTab.close(); } catch (e) {} }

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
      closePayTab();
      return showError('Could not start the payment. Please try again.');
    }
    if (!res.ok || data.error) {
      closePayTab();
      return showError(data.error || 'Could not start the payment.');
    }

    if (data.gateway === 'paddle' && data.transactionId) {
      openPaddle(data, first, last, email);
    } else if (data.gateway === 'gumroad' && data.checkoutUrl) {
      if (payTab) {
        try { payTab.opener = null; } catch (e) {}
        payTab.location.href = data.checkoutUrl;
        // This tab becomes the order page, which shows the downloads once Gumroad confirms the payment.
        window.location.href = data.orderUrl + '&waiting=1';
      } else {
        // Pop-up blocked: pay in this tab; the download link is emailed and the order page is in that email.
        window.location.href = data.checkoutUrl;
      }
    } else if (data.checkoutUrl) {
      btn.textContent = 'Redirecting to secure payment…';
      window.location.href = data.checkoutUrl;
    } else {
      closePayTab();
      showError('Could not start the payment.');
    }
  });
})();
