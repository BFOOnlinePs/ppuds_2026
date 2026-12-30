<?php

return [

    /*
     * عناوين برامج الذكاء الاصطناعي المسموح أن يعود إليها المستخدم بعد الموافقة.
     * لإضافة برنامج جديد يُضاف عنوانه هنا. لا تُستخدم '*': تسمح لأي موقع بانتحال
     * اسم برنامج معروف وطلب موافقة الموظف.
     */
    'redirect_domains' => [
        'https://claude.ai',
        'https://claude.com',
        'https://chatgpt.com',
        'https://vscode.dev',
        'http://localhost', // برامج على جهاز المستخدم: Claude Code وGemini CLI وVS Code
    ],

    /*
     * برامج سطح المكتب التي تعود برابط خاص بها بدل https.
     */
    'custom_schemes' => [
        'cursor',
    ],

];
