@php
    $locale = app()->getLocale();
    $isRtl = in_array($locale, ['ar', 'ur'], true);
    $htmlLang = $locale === 'ur' ? 'ur' : str_replace('_', '-', $locale);
@endphp
<!DOCTYPE html>
<html lang="{{ $htmlLang }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ config('app.name', 'Tandil') }} - {{ __('admin.dashboard') }}</title>

    <!-- Favicon with cache busting -->
    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}?v={{ time() }}">
    <link rel="shortcut icon" type="image/png" href="{{ asset('images/logo.png') }}?v={{ time() }}">
    <link rel="apple-touch-icon" href="{{ asset('images/logo.png') }}?v={{ time() }}">

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    <!-- Scripts / styles: Vite only when manifest is valid; CDN fallback prevents admin 500 on bad deploys -->
    @if (\App\Support\SafeVite::shouldUseBundler())
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @else
        <script src="https://cdn.tailwindcss.com"></script>
        <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js"></script>
        <script>
            document.addEventListener('alpine:init', () => {
                try {
                    if (typeof Alpine !== 'undefined' && Alpine.store('sidebar')) {
                        return;
                    }
                } catch (_) {
                    //
                }
                Alpine.store('sidebar', {
                    open: window.innerWidth > 991,
                    init() {
                        if (window.innerWidth > 991) {
                            this.open = true;
                        }
                    },
                    toggle() {
                        if (window.innerWidth <= 991) {
                            this.open = !this.open;
                            document.body.style.overflow = this.open ? 'hidden' : '';
                        } else {
                            this.open = true;
                        }
                    },
                });
            });
        </script>
    @endif
    <style>
        /* Match app.css 14px base — do not use body * (breaks header SVG sizing). */
        html, body {
            font-size: 14px !important;
        }
    </style>
    
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body class="bg-gray-100 font-sans overflow-x-hidden text-gray-900 antialiased" style="font-family: 'Inter', sans-serif;">
    <div class="flex h-screen overflow-hidden" 
         x-data 
         x-init="
            if (window.Alpine && window.Alpine.store('sidebar')) {
                $store.sidebar.init();
            } else {
                document.addEventListener('alpine:init', () => {
                    if (window.Alpine && window.Alpine.store('sidebar')) {
                        $store.sidebar.init();
                    }
                });
            }
         ">
        
        <!-- Sidebar -->
        @include('components.admin.sidebar')

        <!-- Main Content Area -->
        <div class="relative flex flex-1 flex-col overflow-y-auto overflow-x-hidden w-full max-[991px]:ml-0 min-[992px]:ml-[250px] scroll-smooth">
            <!-- Header -->
            @include('components.admin.header')

            <!-- Main Content -->
            <main class="flex-1 min-w-0 max-[991px]:pl-0 min-[992px]:pl-10 bg-gray-100/80">
                <div class="w-full px-4 py-4 sm:px-5 sm:py-5 md:px-6 md:py-6 lg:px-8 lg:py-8 2xl:px-10 2xl:py-8 text-gray-900" style="max-width: 1600px; margin-left: auto; margin-right: auto;">
                    {{ $slot }}
                </div>
            </main>

            <footer class="flex-shrink-0 border-t border-gray-200 bg-white px-4 py-4 dark:border-gray-700 dark:bg-gray-900 sm:px-6">
                <div class="mx-auto flex max-w-[1600px] flex-col items-center justify-between gap-2 text-center text-xs text-gray-500 dark:text-gray-400 sm:flex-row sm:text-start">
                    <p>&copy; {{ date('Y') }} Tandil</p>
                    <div class="flex items-center gap-4">
                        <a
                            href="{{ route('legal.privacy-policy') }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300"
                        >
                            {{ __('admin.privacy_policy') }}
                        </a>
                        <a
                            href="{{ route('legal.support') }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="font-medium text-indigo-600 hover:text-indigo-800 dark:text-indigo-400 dark:hover:text-indigo-300"
                        >
                            {{ __('admin.support') }}
                        </a>
                    </div>
                </div>
            </footer>
        </div>
    </div>
    
    <!-- Toast Notifications -->
    <x-toast-notifications />
    <x-live-chat-widget />
    @stack('scripts')
</body>
</html>

