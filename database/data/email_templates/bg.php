<?php

/*
 * Bulgarian email templates, as shipped. Keyed by template name (EmailTemplateSeeder).
 *
 * A new Bulgarian language row is seeded from these instead of an English copy
 * (LanguageObserver), and installs that already have the English copies get
 * them by migration where the operator has not changed the text.
 *
 * Written in the polite plural ("Вие"), capitalised as in Bulgarian business
 * letters. "Здравейте, {client_name}" avoids a gendered "Уважаеми/Уважаема".
 * Merge fields ({client_name} ...) are exactly the English template's.
 */

return [
    'Account Signup Email' => [
        'subject' => 'Добре дошли в {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nБлагодарим Ви, че се регистрирахте в {CompanyName}.\n\nПрофилът Ви е създаден и можете да влезете на {whmcs_url}\n\n{CompanyName}",
    ],
    'Email Verification' => [
        'subject' => 'Потвърдете имейл адреса си - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nМоля, потвърдете този имейл адрес, за да можем да Ви изпращаме фактури и известия за профила Ви.\n\nВашият код за потвърждение: {verification_code}\nВъведете го на страницата, която Ви го поиска. Валиден е {code_minutes} минути.\n\nИли потвърдете тук: {verify_url}\nВръзката е валидна 24 часа и потвърждава само имейл адреса.\n\nНе споделяйте този код или връзка с никого.\n\n{CompanyName}",
    ],
    'Password Reset Confirmation' => [
        'subject' => 'Смяна на парола - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nПолучихме заявка за смяна на паролата за Вашия профил.\n\nЗа да зададете нова парола, отворете: {reset_url}\n\n{CompanyName}",
    ],
    'Password Reset Validation' => [
        'subject' => 'Паролата е сменена - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nПаролата Ви беше сменена успешно.\n\n{CompanyName}",
    ],
    'Invoice Created' => [
        'subject' => 'Нова фактура №{invoice_num} - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nЗа Вашия профил е издадена нова фактура №{invoice_num}.\n\nСума за плащане: {invoice_total}\nКраен срок за плащане: {invoice_due_date}\n\n{CompanyName}",
    ],
    'Invoice Payment Confirmation' => [
        'subject' => 'Получено плащане по фактура №{invoice_num} - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nБлагодарим Ви за плащането.\n\nФактура: №{invoice_num}\nСума: {invoice_total}\n\n{CompanyName}",
    ],
    'Invoice Reminder' => [
        'subject' => 'Напомняне за фактура №{invoice_num} - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nНапомняме Ви, че крайният срок за плащане на фактура №{invoice_num} на стойност {invoice_total} е {invoice_due_date}.\n\n{CompanyName}",
    ],
    'Invoice Overdue' => [
        'subject' => 'Просрочена фактура №{invoice_num} - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nФактура №{invoice_num} на стойност {invoice_total} вече е просрочена.\n\nМоля, платете я възможно най-скоро, за да избегнете спиране на услугата.\n\n{CompanyName}",
    ],
    'Service Welcome Email' => [
        'subject' => 'Услугата е активирана - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nВашата услуга {product_name} е активирана.\n\nДомейн: {service_domain}\n\n{CompanyName}",
    ],
    'Service Suspension' => [
        'subject' => 'Услугата е спряна - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nВашата услуга {product_name} ({service_domain}) е спряна.\n\nПричина: {suspend_reason}\n\n{CompanyName}",
    ],
    'Service Unsuspension' => [
        'subject' => 'Услугата е възстановена - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nВашата услуга {product_name} ({service_domain}) е активна отново.\n\n{CompanyName}",
    ],
    'Service Termination' => [
        'subject' => 'Услугата е прекратена - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nВашата услуга {product_name} ({service_domain}) е прекратена.\n\n{CompanyName}",
    ],
    'Cancellation Confirmation' => [
        'subject' => 'Потвърждение за отказ - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nЗаявката Ви за отказ от {product_name} е потвърдена.\n\n{CompanyName}",
    ],
    'Domain Registration Confirmation' => [
        'subject' => 'Домейнът {domain} е регистриран - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nДомейнът Ви {domain} е регистриран.\n\nДата на регистрация: {reg_date}\nДата на изтичане: {expiry_date}\n\n{CompanyName}",
    ],
    'Domain Renewal Reminder' => [
        'subject' => 'Напомняне за подновяване на {domain} - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nДомейнът Ви {domain} трябва да бъде подновен до {expiry_date}.\n\n{CompanyName}",
    ],
    'Support Ticket Opened' => [
        'subject' => '[Тикет #{ticket_id}] {ticket_subject}',
        'message' => "Здравейте, {client_name},\n\nОтворен е нов тикет.\n\nНомер на тикета: #{ticket_id}\nОтдел: {ticket_dept}\nТема: {ticket_subject}\n\n{ticket_message}\n\n{CompanyName}",
    ],
    'Support Ticket Reply' => [
        'subject' => 'Re: [Тикет #{ticket_id}] {ticket_subject}',
        'message' => "Здравейте, {client_name},\n\nИма нов отговор по тикет #{ticket_id}.\n\n{ticket_reply}\n\n{CompanyName}",
    ],
    'Support Ticket Closed' => [
        'subject' => '[Тикет #{ticket_id}] Затворен - {ticket_subject}',
        'message' => "Здравейте, {client_name},\n\nТикет #{ticket_id} е затворен.\n\n{CompanyName}",
    ],
    'Order Confirmation' => [
        'subject' => 'Потвърждение на поръчка №{order_num} - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nБлагодарим Ви за поръчка №{order_num}.\n\nОбща сума: {order_total}\n\n{CompanyName}",
    ],
    'Card Setup Request' => [
        'subject' => 'Моля, добавете карта към профила си - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nМоля, добавете карта към профила си, за да можем да плащаме фактурите Ви с нея. Само Вие можете да добавите картата: въвеждате я сами в защитената форма на нашия доставчик на платежни услуги, а нашите служители никога не я виждат.\n\n{add_card_url}\n\nАко не сте очаквали това съобщение, можете да не го вземате предвид; нищо в профила Ви няма да се промени.\n\n{CompanyName}",
    ],
    'Credit Card Expiry Notice' => [
        'subject' => 'Картата Ви изтича скоро - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nКартата, която пазим за Вашия профил, скоро изтича. Моля, обновете я на {whmcs_url}, за да не бъде отказано плащането на следващата Ви фактура.\n\n{CompanyName}",
    ],
    'Payment Notification Rejected' => [
        'subject' => 'Не успяхме да потвърдим плащането по фактура №{invoice_num} - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nНе успяхме да свържем плащането, за което ни уведомихте, с фактура №{invoice_num}. Моля, проверете основанието за плащане и ни пишете.\n\n{CompanyName}",
    ],
    'Login Email Changed' => [
        'subject' => 'Имейлът за вход в профила Ви в {CompanyName} е променен',
        'message' => "Здравейте, {client_name},\n\nИмейлът за вход в профила Ви беше променен от {previous_email} на {new_email}. Ако това не сте били Вие, свържете се с нас незабавно.\n\n{CompanyName}",
    ],
    'New Device Sign-in' => [
        'subject' => 'Нов вход в профила Ви в {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nВ профила Ви е влязло устройство, което не сме виждали досега.\n\nКога: {login_time}\nУстройство: {login_device}\nIP адрес: {login_ip}\n\nАко това сте били Вие, не е нужно да правите нищо. Ако не сте, сменете паролата си на {whmcs_url} и прекратете непознатите сесии от страницата „Сигурност“.\n\n{CompanyName}",
    ],
    'Domain Move Offered' => [
        'subject' => 'Предложен Ви е домейнът {domain} - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\n{from_name} иска да Ви прехвърли домейна {domain}.\n\nВлезте в профила си и приемете или откажете на страницата „Домейни“ до {expires_on}:\n{client_area_url}/domains\n\nАко не сте очаквали това, можете да не го вземате предвид или да откажете.\n\n{CompanyName}",
    ],
    'Confirmation Code' => [
        'subject' => 'Вашият код за потвърждение - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nИзползвайте този код, за да потвърдите действието, което започнахте в профила си:\n\n{confirmation_code}\n\nКодът е валиден {code_minutes} минути. Ако не сте го поискали, възможно е някой да е влязъл в профила Ви: сменете паролата си.\n\n{CompanyName}",
    ],
    'SSL Certificate Issued' => [
        'subject' => 'Издаден SSL сертификат - {ssl_domain}',
        'message' => "Здравейте, {client_name},\n\nСертификатът за {ssl_domain} е издаден и е готов за инсталиране. Можете да го изтеглите от {whmcs_url}\n\n{CompanyName}",
    ],
    'SSL Certificate Expiring' => [
        'subject' => 'SSL сертификатът изтича след {days_remaining} дни - {ssl_domain}',
        'message' => "Здравейте, {client_name},\n\nСертификатът за {ssl_domain} изтича след {days_remaining} дни. Подновете го на {whmcs_url}, за да избегнете предупреждение в браузъра на посетителите на сайта Ви.\n\n{CompanyName}",
    ],
    'SSL Configuration Required' => [
        'subject' => 'Нужна е настройка на SSL сертификата - {ssl_domain}',
        'message' => "Здравейте, {client_name},\n\nПоръчката Ви на сертификат за {ssl_domain} очаква данни от Вас. Довършете я на {whmcs_url}\n\n{CompanyName}",
    ],
    'Affiliate Welcome Email' => [
        'subject' => 'Партньорска програма - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nДобре дошли в нашата партньорска програма!\n\nВашата партньорска връзка: {affiliate_link}\n\n{CompanyName}",
    ],
    'Automatic Payment Failed' => [
        'subject' => 'Не успяхме да изтеглим плащането по фактура №{invoice_num} - {CompanyName}',
        'message' => "Здравейте, {client_name},\n\nОпитахме да изтеглим {invoice_total} по фактура №{invoice_num} от картата, която пазим за Вас, но плащането не беше прието.\n\nМожете да платите фактурата или да запазите друга карта на {whmcs_url}\n\n{CompanyName}",
    ],
    'Automatic Payment Authentication Required' => [
        'subject' => 'Банката Ви иска да потвърдите плащане - фактура №{invoice_num}',
        'message' => "Здравейте, {client_name},\n\nБанката Ви поиска потвърждение от Вас, преди да освободи {invoice_total} по фактура №{invoice_num}. От картата Ви все още не е изтеглено нищо.\n\nОтворете фактурата на {whmcs_url} и използвайте бутона „Потвърдете с банката си“ в нея. Така ще завършите плащането, което вече започнахме, и няма да бъдете таксувани два пъти.\n\n{CompanyName}",
    ],
    'App Connection Details' => [
        'subject' => 'Данни за връзка с {app_name}',
        'message' => "Здравейте, {client_name},\n\nЕто данните за връзка с приложението, което инсталирахте. Пазете това съобщение на сигурно място - в него има генерирани пароли.\n\n{app_details}\n\n{CompanyName}",
    ],
];
