@extends('statamic::layout')

@section('content')
    @php
        $columnLabel = 'rr:md:hidden rr:block rr:text-xs rr:font-medium rr:uppercase rr:tracking-wider rr:text-gray-500 rr:mb-0.5';
    @endphp
    <div class="rr:pt-6 rr:pb-12">
        <div class="rr:flex rr:flex-wrap rr:items-start rr:justify-between rr:gap-4 rr:mb-1">
            <div class="rr:min-w-0 rr:flex-1">
                <h1 class="rr:text-xl rr:font-semibold rr:text-gray-900">Held spam submissions</h1>
                <p class="rr:text-sm rr:text-gray-600 rr:mt-1">
                    RiffRaff flagged these form submissions before they reached your entries. Check each one and
                    choose Not spam if it was a genuine enquiry. That releases it and tells RiffRaff it got it wrong.
                </p>
            </div>

            @if ($totalCount > 0)
                <details class="rr:relative"
                         onkeydown="if (event.key === 'Escape' && this.open) { this.open = false; this.querySelector('summary').focus(); }">
                    <summary class="rr:list-none rr:cursor-pointer rr:inline-flex rr:items-center rr:px-3 rr:py-1.5 rr:text-sm rr:font-medium rr:rounded-md rr:border rr:border-gray-300 rr:text-gray-600 rr:bg-white rr:hover:bg-gray-50">
                        Delete all&hellip;
                    </summary>
                    <div class="rr:absolute rr:right-0 rr:z-10 rr:mt-2 rr:w-72 rr:max-w-[calc(100vw-2rem)] rr:bg-white rr:border rr:border-gray-200 rr:rounded-md rr:shadow-lg rr:p-4">
                        <p class="rr:text-sm rr:text-gray-700 rr:mb-3">
                            This permanently deletes all {{ $totalCount }} held submission{{ $totalCount === 1 ? '' : 's' }},
                            including any that may have been genuine enquiries.
                        </p>
                        <form method="POST" action="{{ cp_route('riffraff.destroyAll') }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit"
                                    class="rr:inline-flex rr:items-center rr:px-3 rr:py-1.5 rr:text-sm rr:font-medium rr:rounded-md rr:border rr:border-red-300 rr:text-red-600 rr:bg-white rr:hover:bg-red-50">
                                Confirm: delete all {{ $totalCount }}
                            </button>
                        </form>
                    </div>
                </details>
            @endif
        </div>

        @if ($usageView)
            <div class="rr:bg-white rr:border rr:border-gray-200 rr:rounded-md rr:shadow-sm rr:p-4 rr:mt-5">
                <div class="rr:flex rr:items-baseline rr:justify-between rr:flex-wrap rr:gap-2">
                    <div>
                        <h2 class="rr:text-sm rr:font-semibold rr:text-gray-900">RiffRaff usage this month</h2>
                        @if ($usageView['plan_name'])
                            <p class="rr:text-xs rr:text-gray-600 rr:mt-0.5">
                                Plan: {{ $usageView['plan_name'] }}@if ($usageView['is_exempt']) &middot; Exempt @endif
                            </p>
                        @endif
                    </div>
                    <div class="rr:text-right">
                        <p class="rr:font-semibold {{ $usageView['text_color_class'] }}">{{ $usageView['headline'] }}</p>
                        @if ($usageView['resets_at_formatted'])
                            <p class="rr:text-xs rr:text-gray-600 rr:mt-0.5">Resets {{ $usageView['resets_at_formatted'] }}</p>
                        @endif
                    </div>
                </div>

                @unless ($usageView['is_unlimited'])
                    <div class="rr:mt-3">
                        <div class="rr:h-1.5 rr:w-full rr:bg-gray-100 rr:rounded-full rr:overflow-hidden">
                            <div class="rr:h-full rr:rounded-full {{ $usageView['bar_color_class'] }}"
                                 style="{{ $usageView['bar_width_style'] }}"></div>
                        </div>
                        <p class="rr:text-xs rr:text-gray-600 rr:mt-1">{{ $usageView['percent_used'] }}% used</p>
                    </div>
                @endunless

                @if ($usageView['is_over_quota'])
                    <p class="rr:text-xs rr:text-red-600 rr:mt-2">Quota reached. Further submissions will not be checked until the reset date.</p>
                @elseif ($usageView['is_near_cap'])
                    <p class="rr:text-xs rr:text-orange-700 rr:mt-2">Approaching your monthly limit. Consider upgrading before submissions stop being checked.</p>
                @endif
            </div>
        @endif

        @if ($passwordSignInWarning)
            <div role="status" class="rr:bg-amber-50 rr:border rr:border-amber-200 rr:text-amber-900 rr:text-sm rr:rounded-md rr:px-4 rr:py-3 rr:mt-5">
                <strong class="rr:font-semibold">Warning:</strong> {{ $passwordSignInWarning }}
            </div>
        @endif

        @if ($signInRefusal)
            <div role="alert" class="rr:bg-red-50 rr:border rr:border-red-200 rr:text-red-800 rr:text-sm rr:rounded-md rr:px-4 rr:py-3 rr:mt-5">
                <strong class="rr:font-semibold">Problem:</strong> RiffRaff refused to sign this site in, so form submissions are being let through unchecked. RiffRaff said: {{ $signInRefusal }}
            </div>
        @endif

        @if (session('success'))
            <div role="status" tabindex="-1" data-riffraff-outcome class="rr:bg-green-50 rr:border rr:border-green-200 rr:text-green-800 rr:text-sm rr:rounded-md rr:px-4 rr:py-3 rr:mt-5">
                {{ session('success') }}
            </div>
        @endif

        @if (session('warning'))
            <div role="status" tabindex="-1" data-riffraff-outcome class="rr:bg-amber-50 rr:border rr:border-amber-200 rr:text-amber-900 rr:text-sm rr:rounded-md rr:px-4 rr:py-3 rr:mt-5">
                <strong class="rr:font-semibold">Warning:</strong> {{ session('warning') }}
            </div>
        @endif

        @if (session('error'))
            <div role="alert" tabindex="-1" data-riffraff-outcome class="rr:bg-red-50 rr:border rr:border-red-200 rr:text-red-800 rr:text-sm rr:rounded-md rr:px-4 rr:py-3 rr:mt-5">
                <strong class="rr:font-semibold">Problem:</strong> {{ session('error') }}
            </div>
        @endif

        @if ($totalCount > 0)
            <form method="GET" action="{{ cp_route('riffraff.index') }}"
                  class="rr:flex rr:flex-wrap rr:items-end rr:gap-3 rr:mt-6">
                <div class="rr:w-full rr:sm:w-auto">
                    <label for="riffraff-search" class="rr:block rr:text-xs rr:font-medium rr:text-gray-600 rr:mb-1">Search</label>
                    <input type="search" id="riffraff-search" name="q" value="{{ $search }}"
                           placeholder="Search submission content"
                           class="rr:w-full rr:sm:w-64 rr:rounded-md rr:border rr:border-gray-300 rr:text-sm rr:px-3 rr:py-1.5">
                </div>

                <div class="rr:w-full rr:sm:w-auto">
                    <label for="riffraff-form" class="rr:block rr:text-xs rr:font-medium rr:text-gray-600 rr:mb-1">Form</label>
                    <select id="riffraff-form" name="form"
                            class="rr:max-w-full rr:rounded-md rr:border rr:border-gray-300 rr:text-sm rr:px-3 rr:py-1.5">
                        <option value="">All forms</option>
                        @foreach ($formOptions as $option)
                            <option value="{{ $option }}" @selected($formFilter === $option)>{{ $option }}</option>
                        @endforeach
                    </select>
                </div>

                <input type="hidden" name="sort" value="{{ $sort }}">

                <button type="submit"
                        class="rr:inline-flex rr:items-center rr:px-3 rr:py-1.5 rr:text-sm rr:font-medium rr:rounded-md rr:border rr:border-gray-300 rr:text-gray-700 rr:bg-white rr:hover:bg-gray-50">
                    Filter
                </button>

                @if ($search !== '' || $formFilter !== '')
                    <a href="{{ cp_route('riffraff.index', ['sort' => $sort]) }}"
                       class="rr:text-sm rr:text-gray-500 rr:hover:text-gray-700 rr:pb-1.5">
                        Clear
                    </a>
                @endif

                <div class="rr:w-full rr:sm:w-auto rr:sm:ml-auto rr:flex rr:flex-wrap rr:items-center rr:gap-x-3 rr:gap-y-1 rr:text-sm rr:pb-1.5">
                    <span class="rr:text-gray-500">Sort by</span>
                    <a href="{{ cp_route('riffraff.index', array_filter(['q' => $search, 'form' => $formFilter, 'sort' => 'recent'])) }}"
                       class="{{ $sort === 'recent' ? 'rr:font-semibold rr:text-gray-900' : 'rr:text-blue-600 rr:hover:text-blue-700' }}">
                        Most recent
                    </a>
                    <span class="rr:text-gray-300">&middot;</span>
                    <a href="{{ cp_route('riffraff.index', array_filter(['q' => $search, 'form' => $formFilter, 'sort' => 'score'])) }}"
                       class="{{ $sort === 'score' ? 'rr:font-semibold rr:text-gray-900' : 'rr:text-blue-600 rr:hover:text-blue-700' }}">
                        Furthest over threshold
                    </a>
                </div>
            </form>
        @endif

        <div class="rr:bg-white rr:border rr:border-gray-200 rr:rounded-md rr:shadow-sm rr:overflow-hidden rr:mt-4">
            <table role="table" class="rr:block rr:md:table rr:w-full rr:text-sm rr:border-collapse">
                <thead role="rowgroup" class="rr:hidden rr:md:table-header-group rr:bg-gray-50 rr:border-b rr:border-gray-200">
                    <tr role="row">
                        <th role="columnheader" scope="col" class="rr:text-left rr:px-4 rr:py-2 rr:font-medium rr:text-gray-600 rr:uppercase rr:text-xs rr:tracking-wider">Score</th>
                        <th role="columnheader" scope="col" class="rr:text-left rr:px-4 rr:py-2 rr:font-medium rr:text-gray-600 rr:uppercase rr:text-xs rr:tracking-wider">Why it was flagged</th>
                        <th role="columnheader" scope="col" class="rr:text-left rr:px-4 rr:py-2 rr:font-medium rr:text-gray-600 rr:uppercase rr:text-xs rr:tracking-wider">Submission</th>
                        <th role="columnheader" scope="col" class="rr:text-left rr:px-4 rr:py-2 rr:font-medium rr:text-gray-600 rr:uppercase rr:text-xs rr:tracking-wider">Form</th>
                        <th role="columnheader" scope="col" class="rr:text-left rr:px-4 rr:py-2 rr:font-medium rr:text-gray-600 rr:uppercase rr:text-xs rr:tracking-wider">Flagged</th>
                        <th role="columnheader" scope="col" class="rr:px-4 rr:py-2"><span class="rr:sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody role="rowgroup" class="rr:block rr:md:table-row-group">
                    @forelse ($submissions as $item)
                        <tr role="row" class="rr:block rr:md:table-row rr:p-4 rr:md:p-0 rr:border-b rr:border-gray-200 rr:last:border-b-0 rr:align-top">
                            <td role="cell" class="rr:block rr:md:table-cell rr:px-0 rr:py-1.5 rr:md:px-4 rr:md:py-3 rr:md:whitespace-nowrap">
                                <span class="{{ $columnLabel }}">Score</span>
                                <span class="rr:inline-flex rr:items-center rr:px-2 rr:py-0.5 rr:rounded rr:text-xs rr:font-semibold {{ $item['score_view']['is_over'] ? 'rr:bg-red-100 rr:text-red-700' : 'rr:bg-amber-100 rr:text-amber-700' }}">
                                    {{ $item['score_view']['score'] }} / {{ $item['score_view']['threshold'] }}
                                </span>
                                <p class="rr:text-xs rr:text-gray-500 rr:mt-1">{{ $item['score_view']['margin_label'] }}</p>
                            </td>
                            <td role="cell" class="rr:block rr:md:table-cell rr:px-0 rr:py-1.5 rr:md:px-4 rr:md:py-3 rr:text-gray-800 rr:md:max-w-xs rr:break-words">
                                <span class="{{ $columnLabel }}">Why it was flagged</span>
                                @if (count($item['reasons']))
                                    <p>{{ $item['reasons'][0] }}</p>
                                    @if (count($item['reasons']) > 1)
                                        <p class="rr:text-xs rr:text-gray-500 rr:mt-0.5">
                                            +{{ count($item['reasons']) - 1 }} more reason{{ count($item['reasons']) - 1 === 1 ? '' : 's' }}
                                        </p>
                                    @endif
                                @else
                                    <span class="rr:text-gray-500">No reasons recorded</span>
                                @endif
                            </td>
                            <td role="cell" class="rr:block rr:md:table-cell rr:px-0 rr:py-1.5 rr:md:px-4 rr:md:py-3 rr:text-gray-700 rr:md:max-w-xs rr:break-words">
                                <span class="{{ $columnLabel }}">Submission</span>
                                {{ $item['preview'] !== '' ? $item['preview'] : 'No preview available' }}
                            </td>
                            <td role="cell" class="rr:block rr:md:table-cell rr:px-0 rr:py-1.5 rr:md:px-4 rr:md:py-3 rr:break-words">
                                <span class="{{ $columnLabel }}">Form</span>
                                <a class="rr:text-blue-600 rr:underline rr:hover:text-blue-700" href="{{ cp_route('forms.show', $item['form_slug']) }}">
                                    {{ $item['form_slug'] }}
                                </a>
                            </td>
                            <td role="cell" class="rr:block rr:md:table-cell rr:px-0 rr:py-1.5 rr:md:px-4 rr:md:py-3 rr:text-gray-600 rr:md:whitespace-nowrap" title="{{ $item['flagged_at_formatted'] }}">
                                <span class="{{ $columnLabel }}">Flagged</span>
                                {{ $item['flagged_at_human'] }}
                            </td>
                            <td role="cell" class="rr:block rr:md:table-cell rr:px-0 rr:pt-3 rr:pb-0 rr:md:px-4 rr:md:py-3">
                                <div class="rr:flex rr:flex-wrap rr:items-center rr:gap-2 rr:md:justify-end">
                                    <a href="{{ cp_route('riffraff.show', ['id' => $item['id']]) }}"
                                       aria-label="Review, {{ $item['form_slug'] }} form, flagged {{ $item['flagged_at_human'] }}"
                                       class="rr:inline-flex rr:items-center rr:px-3 rr:py-1.5 rr:text-sm rr:font-medium rr:rounded-md rr:border rr:border-gray-300 rr:text-gray-700 rr:bg-white rr:hover:bg-gray-50">
                                        Review
                                    </a>
                                    <form method="POST" action="{{ cp_route('riffraff.store', ['id' => $item['id']]) }}">
                                        @csrf
                                        <button type="submit"
                                                aria-label="Not spam, {{ $item['form_slug'] }} form, flagged {{ $item['flagged_at_human'] }}"
                                                class="rr:inline-flex rr:items-center rr:px-3 rr:py-1.5 rr:text-sm rr:font-semibold rr:rounded-md rr:border rr:border-transparent rr:text-white rr:bg-green-700 rr:hover:bg-green-800">
                                            Not spam
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr role="row" class="rr:block rr:md:table-row">
                            <td role="cell" colspan="6" class="rr:block rr:md:table-cell rr:px-4 rr:py-10 rr:text-center">
                                @if ($totalCount === 0)
                                    <p class="rr:text-sm rr:font-medium rr:text-gray-700">Nothing held for review</p>
                                    <p class="rr:text-xs rr:text-gray-500 rr:mt-1">Every form submission is currently reaching your entries as normal.</p>
                                @else
                                    <p class="rr:text-sm rr:font-medium rr:text-gray-700">No submissions match your search</p>
                                    <p class="rr:text-xs rr:text-gray-500 rr:mt-1">Try a different search term, or clear the filters above.</p>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if (session('success') || session('warning') || session('error'))
        <script>
            window.addEventListener('load', function () {
                window.requestAnimationFrame(function () {
                    window.requestAnimationFrame(function () {
                        var outcome = document.querySelector('[data-riffraff-outcome]');

                        if (outcome) {
                            outcome.focus();
                        }
                    });
                });
            });
        </script>
    @endif
@endsection
