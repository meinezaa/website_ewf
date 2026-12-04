@php
    $selectedCategoryKey = request()->query('category');
    $visibleCategoryStatusRows = collect($categoryStatusRows)
        ->where('key', $selectedCategoryKey)
        ->values();
    $selectedCategoryRow = $visibleCategoryStatusRows->first();
@endphp
<section class="hrd-view" id="view-category-details" data-title="Rincian {{ $selectedCategoryRow['label'] ?? 'kategori pendaftar' }}" data-applicants-url="{{ route('hrd.dashboard') }}" hidden>
    <div class="hrd-page-heading">
        <div>
            <span class="hrd-overline">REKRUTMEN · KATEGORI PENDAFTAR</span>
            <h1>Rincian pendaftar {{ $selectedCategoryRow['label'] ?? 'kategori' }}</h1>
            <p>Pilih angka status untuk melihat daftar kandidat yang sesuai dengan kategori ini.</p>
        </div>
    </div>

    <div class="hrd-category-cards" aria-label="Kategori pendaftar">
        @foreach ($visibleCategoryStatusRows as $row)
            @php
                $categoryStyle = match ($row['key']) {
                    'staff' => ['class' => 'staff', 'icon' => 'bi-person-workspace'],
                    'magang' => ['class' => 'magang', 'icon' => 'bi-mortarboard'],
                    default => ['class' => 'pkl', 'icon' => 'bi-journal-bookmark'],
                };
            @endphp
            <button class="hrd-category-card hrd-category-card--{{ $categoryStyle['class'] }}" type="button" data-category-applicants="{{ $row['key'] }}" aria-label="Lihat semua pendaftar kategori {{ $row['label'] }}, {{ number_format($row['total'], 0, ',', '.') }} pendaftar">
                <span class="hrd-category-card-heading"><i class="bi {{ $categoryStyle['icon'] }}" aria-hidden="true"></i>{{ $row['label'] }}</span>
                <strong class="hrd-category-card-total" data-category-total="{{ $row['key'] }}">{{ number_format($row['total'], 0, ',', '.') }}</strong>
                <span class="hrd-category-card-caption">pendaftar</span>
                <span class="hrd-category-card-statuses">
                    <span>Menunggu <b data-category-status="{{ $row['key'] }}-pending">{{ number_format($row['pending'], 0, ',', '.') }}</b></span>
                    <span>Diproses <b data-category-status="{{ $row['key'] }}-in_review">{{ number_format($row['in_review'], 0, ',', '.') }}</b></span>
                    <span>Diterima <b data-category-status="{{ $row['key'] }}-accepted">{{ number_format($row['accepted'], 0, ',', '.') }}</b></span>
                    <span>Selesai <b data-category-status="{{ $row['key'] }}-completed">{{ number_format($row['completed'], 0, ',', '.') }}</b></span>
                    <span>Ditolak <b data-category-status="{{ $row['key'] }}-rejected">{{ number_format($row['rejected'], 0, ',', '.') }}</b></span>
                </span>
                <span class="hrd-category-card-link">Lihat daftar kandidat</span>
            </button>
        @endforeach
    </div>

    <section class="hrd-panel hrd-category-breakdown">
        <div class="hrd-panel-heading">
            <div><h2>Rincian status kategori {{ $selectedCategoryRow['label'] ?? '' }}</h2><p>Status dihitung untuk setiap pendaftar dalam kategori ini.</p></div>
        </div>
        <div class="hrd-table-wrap"><table class="hrd-table hrd-status-breakdown" data-applicants-url="{{ route('hrd.dashboard') }}"><thead><tr><th>KATEGORI</th><th>MENUNGGU</th><th>DI PROSES</th><th>DITERIMA</th><th>SELESAI</th><th>DITOLAK</th><th>TOTAL</th></tr></thead><tbody id="hrdStatusBreakdown">
            @foreach ($visibleCategoryStatusRows as $row)
                <tr>
                    <td>{{ $row['label'] }}</td>
                    @foreach (['pending' => 'Menunggu', 'in_review' => 'Diproses', 'accepted' => 'Diterima', 'completed' => 'Selesai', 'rejected' => 'Ditolak'] as $status => $statusLabel)
                        <td><button class="hrd-status-count" type="button" data-category="{{ $row['key'] }}" data-status="{{ $status }}" aria-label="Lihat pendaftar {{ $row['label'] }} dengan status {{ $statusLabel }}: {{ number_format($row[$status], 0, ',', '.') }}" @disabled($row[$status] === 0)>{{ number_format($row[$status], 0, ',', '.') }}</button></td>
                    @endforeach
                    <td><button class="hrd-status-count hrd-status-count--total" type="button" data-category="{{ $row['key'] }}" aria-label="Lihat semua pendaftar kategori {{ $row['label'] }}: {{ number_format($row['total'], 0, ',', '.') }}" @disabled($row['total'] === 0)><strong>{{ number_format($row['total'], 0, ',', '.') }}</strong></button></td>
                </tr>
            @endforeach
        </tbody></table></div>
    </section>
</section>
