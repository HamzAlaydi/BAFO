<?php

declare(strict_types=1);

/*
| Billing module strings (plans, subscriptions, checkout, invoices, fees covered).
| Keys: billing.errors.<code>, billing.validation.*, billing.attributes.<field>,
| billing.enums.<enum_snake>.<value> (CONVENTIONS §6.2). Keep the same keys as lang/ar/billing.php.
*/

return [
    'errors' => [
        // FEEDBACK_R1 §18.1.
        'plan_contact_only' => 'This plan is quote-based; request a quote from the enterprise page.',
        // «مساعد بافو» (the enterprise AI assistant).
        'assistant_unavailable' => 'The BAFO assistant is not available right now. You can send your request with the form.',
        'assistant_turn_limit_reached' => 'This conversation has reached its limit. Finish your request with the form; we filled in what you told us.',
        'plan_required' => 'Joining needs an active plan or a sponsored participation pass.',
        'purchase_not_available_on_platform' => 'Purchases are available on the BAFO website only.',
        'billing_profile_incomplete' => 'Complete your organisation billing details before you buy.',
        'return_url_not_allowed' => 'The return address is not allowed.',
        'plan_not_available' => 'This plan is not available.',
        'seats_out_of_range' => 'Choose between :min and :max users.',
        'subscription_downgrade_not_allowed' => 'You cannot buy a lower plan while your current plan is active.',
        'subscription_renewal_too_early' => 'You can renew in the last days of your current plan.',
        'trial_not_available' => 'The free trial is not available for your organisation.',
        'coupon_invalid' => 'This code is not valid.',
        'coupon_expired' => 'This code is not valid at this time.',
        'coupon_not_applicable' => 'This code does not apply to this purchase.',
        'coupon_exhausted' => 'This code has been used up.',
        'invoice_pdf_not_ready' => 'The invoice file is not ready yet.',
        'sponsorship_not_enabled' => 'Fees covered is not enabled for your organisation.',
        'sponsorship_locked' => 'This change is not allowed after passes were paid for.',
        'sponsorship_payment_required' => 'Pay for :count sponsored participation passes first.',
        'sponsorship_already_funded' => 'There is nothing to pay for. Publish or invite directly.',
        'invalid_webhook' => 'The webhook signature is not valid.',
        'gateway_error' => 'The payment gateway did not respond. Try again.',
        'gateway_not_configured' => 'Online payment is not available right now.',
        'einvoicing_not_configured' => 'E-invoicing is not configured right now.',
        'credit_note_not_issued' => 'A credit note can only be recorded for an issued tax invoice. This invoice has not been issued (pending, rejected or failed).',
        'invitation_cutoff_passed' => 'The time to invite participants has passed.',
    ],

    'validation' => [
        'phone' => 'Enter a valid Saudi mobile number, for example 0501234567.',
        'seats_required' => 'Enter the number of users.',
        'seats_positive' => 'The number of users must be at least 1.',
        'period_invalid' => 'The end must be after the start.',
        'reason_required' => 'Enter a reason.',
        'reference_required' => 'Enter the reference.',
        'billing_profile_field_missing' => ':attribute is required for billing.',
        'item_codes' => [
            'invitation_duplicate' => 'This company is already invited.',
            'cannot_invite_own_organization' => 'You cannot invite your own organisation.',
            'vendor_blocked' => 'This vendor is blocked.',
            'vendor_not_found' => 'This vendor was not found.',
            'not_found' => 'This organisation was not found.',
        ],
    ],

    'attributes' => [
        'legal_name_ar' => 'Legal name (Arabic)',
        'cr_number' => 'CR number',
        'city' => 'City',
        'address_building_number' => 'Building number',
        'address_street' => 'Street',
        'address_district' => 'District',
        'address_postal_code' => 'Postal code',
        'vat_number' => 'VAT number',
        'plan_id' => 'Plan',
        'interval' => 'Billing period',
        'seats' => 'Users',
        'coupon_code' => 'Coupon code',
        'return_url' => 'Return address',
        'code' => 'Code',
        'purpose' => 'Purpose',
        'competition_id' => 'Competition',
        'mode' => 'Fees covered',
        'max_passes' => 'Maximum passes',
        'intent' => 'Intent',
        'invitations' => 'Invitations',
        'invitations.email' => 'Email',
        'invitations.organization_id' => 'Organisation',
        'invitations.vendor_id' => 'Vendor',
        'invitations.name' => 'Contact name',
    ],

    'lines' => [
        'plan' => ':plan plan, :interval',
        'custom_seats' => ':plan plan, :seats users, :interval',
        'sponsored_pass' => 'Sponsored participation pass, :reference',
    ],

    'gateway' => [
        'description' => 'BAFO order :id',
    ],

    'voucher' => [
        'reason' => 'Unused passes :reference',
    ],

    'fake_pay' => [
        'title' => 'BAFO test payment',
        'test_mode' => 'Test mode',
        'merchant' => 'You are paying BAFO. No real money moves on this page.',
        'subtotal' => 'Subtotal',
        'credit' => 'Credit from your current plan',
        'discount' => 'Discount',
        'vat' => 'VAT :rate%',
        'total' => 'Total',
        'approve' => 'Approve payment',
        'decline' => 'Decline',
        'declined_message' => 'The payment was declined on the test page.',
        'not_pending' => 'This payment is already processed (:status).',
        'hint' => 'Prices exclude VAT; VAT is added above.',
    ],

    'invoice' => [
        'title' => 'Tax invoice',
        'credit_note_title' => 'Credit note',
        'number' => 'Invoice number',
        'credit_note_number' => 'Credit note number',
        'original_invoice' => 'Original invoice',
        'original_issue_date' => 'Original invoice date',
        'issue_date' => 'Issue date',
        'supply_date' => 'Supply date',
        'issued_at' => 'Issued at',
        'seller' => 'Seller',
        'buyer' => 'Buyer',
        'vat_number' => 'VAT number',
        'cr_number' => 'CR number',
        'description' => 'Description',
        'quantity' => 'Quantity',
        'unit_price' => 'Unit price',
        'net' => 'Amount',
        'subtotal' => 'Subtotal',
        'discount' => 'Discount',
        'taxable' => 'Taxable amount',
        'vat' => 'VAT :rate%',
        'total' => 'Total incl. VAT',
    ],

    // Why a tax invoice is held as pending (stored in einvoice_last_error, read by ops).
    'einvoicing' => [
        'held' => [
            'seller_vat_missing' => 'The seller VAT number (SELLER_VAT_NUMBER) is not set or still the placeholder, so the tax invoice is held until it is.',
            'seller_vat_invalid' => 'The seller VAT number (SELLER_VAT_NUMBER) is invalid: it must be 15 digits starting and ending with 3.',
            'seller_name_missing' => 'The seller name (SELLER_NAME_AR) is not set or still the placeholder.',
            'seller_name_too_long' => 'The seller name (SELLER_NAME_AR) is longer than the QR code allows (255 bytes).',
            'seller_name_en_placeholder' => 'The seller English name (SELLER_NAME_EN) is still the placeholder: set it, or leave it empty to print the Arabic name.',
            'seller_address_missing' => 'The seller address (SELLER_ADDRESS) is not set or still the placeholder.',
            'seller_cr_placeholder' => 'The seller CR number (SELLER_CR_NUMBER) is still the placeholder.',
            'driver_refused' => 'The e-invoicing driver ":driver" is refused in production. Set EINVOICING_DRIVER=phase1.',
            'driver_unknown' => 'Unknown e-invoicing driver ":driver". Check EINVOICING_DRIVER.',
        ],
    ],

    'enums' => [
        'lead_source' => [
            'form' => 'Form',
            'ai_assistant' => 'BAFO assistant',
        ],
        'assistant_stage' => [
            'collecting' => 'Collecting details',
            'confirming' => 'Awaiting confirmation',
            'confirmed' => 'Sent',
        ],
        'lead_status' => [
            'new' => 'New',
            'contacted' => 'Contacted',
            'qualified' => 'Qualified',
            'won' => 'Won',
            'lost' => 'Lost',
        ],
        'erp_system' => [
            'sap' => 'SAP',
            'oracle' => 'Oracle',
            'microsoft_dynamics' => 'Microsoft Dynamics',
            'odoo' => 'Odoo',
            'other' => 'Other',
            'none' => 'None',
        ],
        'lead_timeline' => [
            'asap' => 'Immediately',
            'within_3_months' => 'Within 3 months',
            'within_6_months' => 'Within 6 months',
            'within_12_months' => 'Within 12 months',
            'exploring' => 'Exploring options',
        ],
        'procurement_value_period' => [
            'annual' => 'Annual',
            'monthly' => 'Monthly',
        ],
        'entitlement_source' => [
            'plan' => 'Plan',
            'sponsored_pass' => 'Sponsored participation pass',
            'grant' => 'Grant',
        ],
        'coupon_kind' => [
            'coupon' => 'Coupon',
            'voucher' => 'Voucher',
        ],
        'discount_type' => [
            'percent' => 'Percent',
            'fixed' => 'Fixed amount',
        ],
        'coupon_scope' => [
            'any' => 'Any purchase',
            'subscription' => 'Subscriptions',
            'sponsorship' => 'Fees covered',
        ],
        'payment_purpose' => [
            'subscription' => 'Subscription',
            'sponsorship' => 'Fees covered',
        ],
        'payment_status' => [
            'pending' => 'Pending',
            'succeeded' => 'Succeeded',
            'failed' => 'Failed',
            'expired' => 'Expired',
            'refunded' => 'Refunded',
        ],
        'payment_line_kind' => [
            'plan' => 'Plan',
            'custom_seats' => 'Custom seats',
            'sponsored_pass' => 'Sponsored participation pass',
        ],
        'subscription_source' => [
            'paid' => 'Paid',
            'trial' => 'Trial',
            'grant' => 'Grant',
        ],
        'billing_interval' => [
            'monthly' => 'Monthly',
            'annual' => 'Annual',
        ],
        'subscription_status' => [
            'pending_payment' => 'Pending payment',
            'active' => 'Active',
            'superseded' => 'Superseded',
            'expired' => 'Expired',
            'cancelled' => 'Cancelled',
        ],
        'sponsorship_mode' => [
            'all' => 'All invitees',
            'selected' => 'Selected invitees',
        ],
        'sponsorship_status' => [
            'draft' => 'Draft',
            'active' => 'Active',
            'settled' => 'Settled',
        ],
        'pass_source' => [
            'purchase' => 'Purchase',
            'freed_slot' => 'Freed slot',
            'admin_grant' => 'Admin grant',
        ],
        'pass_status' => [
            'pending' => 'Pending',
            'reserved' => 'Reserved',
            'joined' => 'Joined',
            'released' => 'Released',
            'unused' => 'Unused',
            'void' => 'Void',
        ],
        'pass_release_reason' => [
            'declined' => 'Declined',
            'revoked' => 'Invitation revoked',
            'covered_by_own_plan' => 'Covered by own plan',
            'duplicate_organization' => 'Duplicate organisation',
        ],
        'invoice_type' => [
            'tax_invoice' => 'Tax invoice',
            'credit_note' => 'Credit note',
        ],
        'e_invoice_status' => [
            'pending' => 'Pending',
            'generated' => 'Generated locally (phase 1)',
            'cleared' => 'Cleared',
            'reported' => 'Reported',
            'rejected' => 'Rejected',
            'failed' => 'Failed',
        ],
        'coverage' => [
            'sponsored' => 'Fees covered',
            'own_plan' => 'Own plan',
            'none' => 'Not covered',
        ],
        'access_state' => [
            'join_required' => 'Join to take part',
            'plan_required' => 'Plan required',
            'full' => 'Full access',
            'read_only' => 'Read only',
            'unavailable' => 'Unavailable',
        ],
        'quote_line_reason' => [
            'not_selected' => 'Not selected',
            'cap_reached' => 'Pass limit reached',
            'own_plan' => 'Covered by own plan',
        ],
        'sponsorship_intent' => [
            'publish' => 'Publish',
            'invite' => 'Invite',
        ],
        'gateway_payment_status' => [
            'paid' => 'Paid',
            'failed' => 'Failed',
            'pending' => 'Pending',
        ],
        'purchase_kind' => [
            'new' => 'New subscription',
            'renewal' => 'Renewal',
            'upgrade' => 'Upgrade',
        ],
    ],

    // FEEDBACK_R1 §11.2: enterprise request-a-quote leads.
    'enterprise_lead' => [
        'fields' => [
            'company_name' => 'Company name',
            'contact_name' => 'Contact name',
            'email' => 'E-mail',
            'phone' => 'Mobile number',
            'procurement_staff_count' => 'Procurement staff',
            'users_count' => 'Users',
            'procurement_value_minor' => 'Procurement value',
            'procurement_value_period' => 'Procurement value period',
            'erp_system' => 'ERP system',
            'erp_other' => 'System name',
            'active_suppliers_count' => 'Active suppliers',
            'approved_suppliers_count' => 'Approved suppliers',
            'budget_minor' => 'Budget for the new system',
            'timeline' => 'Timeline',
            'message' => 'Your message',
            'website_url' => 'Website',
        ],
    ],

    // «مساعد بافو»: server replies (when the server overrides the model) and the fake driver's script.
    'assistant' => [
        'fallback' => 'Sorry, I could not process that message. You can try again, or send your request with the form on this page.',
        'need_required' => 'To send your request I first need: :fields.',
        'confirm_first' => 'Before I send anything, please review the summary of your request and confirm it, or tell me what to change.',
        'confirm_changed' => 'I updated your details. Please review the summary again and confirm sending it.',
        'transcript' => 'BAFO assistant conversation',
        'fake' => [
            'questions' => [
                'company_name' => 'What is the name of your company or entity?',
                'contact_name' => 'Who should we contact?',
                'email' => 'What e-mail address should we use?',
                'phone' => 'What is your mobile number? You can type "skip".',
                'team' => 'How many procurement staff do you have, and how many users do you expect on the platform?',
                'procurement_value' => 'What is your approximate procurement value in Saudi riyals, annual or monthly?',
                'erp' => 'Which ERP do you use: SAP, Oracle, Microsoft Dynamics, Odoo, another system, or none?',
                'suppliers' => 'How many active suppliers do you have, and how many of them are approved?',
                'budget' => 'What budget is allocated for the new system, in Saudi riyals?',
                'timeline' => 'When would you like to start: immediately, within 3, 6 or 12 months, or are you still exploring?',
                'message' => 'Are there any needs or features you would like to add?',
            ],
            'ack' => 'Thank you.',
            'invalid_email' => 'I could not find an e-mail address in your message.',
            'required' => 'I need this to send your request.',
            'summary_intro' => 'Here is a summary of your request:',
            'summary_confirm' => 'Shall I send it? Reply "yes" to confirm, or switch to the form to change any detail.',
            'confirm_again' => 'To send it, reply "yes", or switch to the form to change any detail.',
            'sent' => 'Your request has been sent. Our sales team will contact you within two business days, and a confirmation e-mail is on its way.',
        ],
    ],

    'mail' => [
        'enterprise_lead_received' => [
            'subject' => 'We received your quote request — BAFO',
            'greeting' => 'Thank you for contacting BAFO,',
            'greeting_named' => 'Thank you, :name,',
            'intro' => 'We received your quote request for the enterprise and semi-government plan. Our sales team will contact you soon.',
            'summary_heading' => 'What you sent us',
            'outro' => 'To add anything, simply reply to this e-mail.',
            'outro_contacts' => 'Contact us: :contacts',
        ],
        'enterprise_lead_internal' => [
            'subject' => 'New quote request: :company',
            'heading' => 'New quote request',
            'intro' => 'A quote request for the enterprise and semi-government plan arrived. Follow it up in the ops panel.',
            'summary_heading' => 'Request details',
            'action' => 'Open the leads',
        ],
    ],
];
