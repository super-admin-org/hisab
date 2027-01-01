<p>{{ __('No company is chosen. Create the first one on the command line:') }}</p>
<pre>php artisan hisab:company ACME "Acme Ltd" --start={{ now()->year }}-01-01</pre>
<p>{{ __('With several companies, set HISAB_COMPANY_ID or call CurrentCompany::resolveUsing().') }}</p>
