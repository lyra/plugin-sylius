# 1.4.3, 2026-12-28:
- Bug fix: Fixed security vulnerability related to possibility to transform other clients carts to orders.
- Bug fix: Reject empty keys when checking return and IPN signatures.

# 1.4.2, 2026-09-08:
- Bug fix: Fix PHP warning undefined array index on some refund cases.
- Bug fix: Fix PHP possible error on undefined or null variable.
- Update list of supported payment means.
- Update list of supported currencies.
- Add new payment status CAPTURE_PENDING.

# 1.4.1, 2025-11-04:
- Bug fix: Fix embedded payment form display error triggered when shipping fee is zero.

# 1.4.0, 2025-08-21:
- Bug fix: Fix shipping data mapping in payment request.
- Send shopping cart content in payment request.
- Update some configuration fields translations.
- Update list of supported payment means.
- Update list of supported currencies.

# 1.3.2, 2025-02-25:
- Bug fix: Fix error related to multiple submissions of the payment form.

# 1.3.1, 2025-02-11:
- Bug fix: Fix error related to order number duplication.
- Bug fix: Fix error related to updating cart when payment process started.

# 1.3.0, 2024-12-17:
- Plugin headless mode integration.

# 1.2.1, 2024-12-10:
- Bug fix: Fix error related to amount inconsistency on payment validation.
- Improve custom theme management for plugin configuration page.

# 1.2.0, 2024-11-18:
- Manage extended IPN calls (transaction validation, refund and cancellation).
- Use state machine to update order checkout status.
- Take into account shipping status for virtual products.
- Bug fix: Fix error related to order identifier management.

# 1.1.2, 2024-08-06:
- Bug fix: Fix error related to checkout state update at the end of the order.
- Bug fix: Fix error related to sending confirmation email.

# 1.1.1, 2024-07-26:
- Bug fix: Fix error related to form validation.
- Improve translations management.

# 1.1.0, 2024-07-01:
- [smartform] Use payment means selection buttons mode for Smartform.
- [technical] Added possibility to install plugin via composer.

# 1.0.0, 2024-05-02:
- New plugin for Sylius 1.12.x.
