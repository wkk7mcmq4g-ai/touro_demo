<?php

/*
 * MCP: lets an AI assistant (Claude) read the database through the app — POST /mcp.
 * Read only. Off unless MCP_TOKEN is set in .env. See docs/mcp.md.
 */
return [

    // The secret the assistant sends: "Authorization: Bearer <token>" or /mcp/<token>. Empty = off.
    'token' => env('MCP_TOKEN', ''),

    // Optional: a MySQL user that may only SELECT (recommended). Empty = the app's own user,
    // still inside a READ ONLY transaction.
    'db_username' => env('MCP_DB_USERNAME', ''),
    'db_password' => env('MCP_DB_PASSWORD', ''),

    'max_rows' => 500,
    'default_rows' => 200,
    'timeout_seconds' => 15,
    'max_text' => 1000,

    // Columns never shown (any table or view, by name): customers' names and contact details,
    // staff ID/pay, bank details, passwords and keys, file contents. A query may not name them;
    // `SELECT *` returns them as «[hidden]» (or '' when empty). Phone numbers and e-mail addresses
    // inside any other text (notes…) are replaced too.
    'hidden_columns' => [
        // customers / passengers
        'PassengerName', 'PassengerList', 'LeadName', 'LeadPhone', 'LesseeName',
        // contact details (customers, drivers, guides)
        'Phones', 'phone', 'MobilePhone', 'DriverPhone', 'Email', 'AssistantEmail', 'TelegramID', 'telegram_id',
        'first_name', 'last_name', 'fname', 'lname',
        // staff and bank
        'IDNumber', 'LicenceNumber', 'Salary', 'Benefits', 'AssistantAMKA', 'IBAN', 'BankAccount',
        // credentials
        'password', 'apikey', 'remember_token',
        // file contents
        'Attachment', 'Attachments', 'Picture', 'userpic',
    ],

    // Tables and views the assistant may not read at all: logins, keys, logs that hold old values.
    'blocked_tables' => [
        'MyAthensTransfersAPP_users', 'MyAthensTransfersAPP_users_copy', 'calusers', 'elorus_Settings',
        'MyAthensTransfersAPP_settings', 'MyAthensTransfersAPP_settings_copy',
        'myat_activity_log', 'myat_audit_audit', 'app_logs', 'access_log',
        'telegram_messages', 'telegram_users', 'sms', 'emails_sent',
    ],

    // Short notes on the main tables, shown by list_tables.
    'notes' => [
        'transfers' => 'One row per job (transfer or tour). TransferDate/TransferTime, TransferType, From/To, Pax, Status, cID_Customer → counterparties.CID, vid → vehicles.VehicleID, CoachCompanyID → counterparties.CID (outside coach), cID_Assistant → counterparties.CID (guide). Money: SalePrice, PurchasePrice, Expense…; Income/Assets and the *Flag columns are calculated by the database.',
        'transfers_archive' => 'Old transfers moved out of `transfers`, same columns.',
        'counterparties' => 'Customers, suppliers, outside coach companies and guides (CID). CounterShortName = name; IsSupplier/IsCoach/IsAssistant say which.',
        'drivers' => 'Drivers (DriverID, Fullname, Active).',
        'vehicles' => 'Fleet (VehicleID, VehicleName, LicencePlate, Passengers, Active).',
        'vehicle_assignments' => 'Which driver drives which vehicle on which day (VehicleID, DriverID, AssignmentDate).',
        'price_list_transfers' => 'Products (extras) on a transfer: TransferID, ProductID, PriceValue.',
        'price_list' => 'Customer price lists (cid_Customer, Product, CarType, PriceValue).',
        'transfer_charges' => 'Extra charges and expenses per transfer.',
        'transfer_notes' => 'Notes / issues per transfer (Category, Status).',
        'expenses' => 'Company expenses (vehicle, driver, category, amounts).',
        'fuel_register' => 'Fuel per driver and vehicle.',
        'PaymentsReceived' => 'Payments from customers (CID_Customer, PaymentDate, PaymentAmount).',
        'tours' => 'Tour catalogue.',
        'status_values' => 'Transfer statuses and their group.',
        'myat_projects' => 'Projects (Εργασίες).',
        'myat_tasks' => 'Tasks, per project.',
    ],
];
