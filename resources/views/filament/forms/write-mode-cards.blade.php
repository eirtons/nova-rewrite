@php
    $current = (string) ($getState() ?? 'normal');
    $statePath = $getStatePath();
    $cards = [
        'paused' => [
            'title' => '暂停',
            'desc' => '停止采集与 AI 改写',
            'border' => '#475569',
            'bg' => '#f8fafc',
            'dot' => '#475569',
            'badgeBg' => '#e2e8f0',
            'badgeColor' => '#334155',
        ],
        'normal' => [
            'title' => '正常',
            'desc' => '按时间段与配额',
            'border' => '#16a34a',
            'bg' => '#f0fdf4',
            'dot' => '#16a34a',
            'badgeBg' => '#dcfce7',
            'badgeColor' => '#166534',
        ],
        'fast' => [
            'title' => '快速',
            'desc' => '不限时间段与配额，门禁不变',
            'border' => '#d97706',
            'bg' => '#fffbeb',
            'dot' => '#d97706',
            'badgeBg' => '#fef3c7',
            'badgeColor' => '#92400e',
        ],
    ];
@endphp

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;">
    @foreach ($cards as $value => $card)
        @php $active = $current === $value; @endphp
        <label style="position:relative;display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border-radius:10px;cursor:pointer;border:{{ $active ? '1.5px solid '.$card['border'] : '1px solid #e5e7eb' }};background:{{ $active ? $card['bg'] : '#ffffff' }};transition:border-color .15s,background-color .15s;">
            <input
                type="radio"
                name="{{ $statePath }}"
                value="{{ $value }}"
                wire:model.live="{{ $statePath }}"
                style="position:absolute;opacity:0;width:1px;height:1px;pointer-events:none;"
            />
            <span style="flex-shrink:0;margin-top:3px;width:16px;height:16px;border-radius:9999px;box-sizing:border-box;border:{{ $active ? '5px solid '.$card['dot'] : '1.5px solid #d1d5db' }};background:#ffffff;"></span>
            <span style="flex:1;min-width:0;display:flex;flex-direction:column;gap:2px;">
                <span style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
                    <span style="font-size:14px;font-weight:600;color:#111827;line-height:1.4;">{{ $card['title'] }}</span>
                    @if ($active)
                        <span style="font-size:11px;font-weight:500;padding:1px 7px;border-radius:9999px;background:{{ $card['badgeBg'] }};color:{{ $card['badgeColor'] }};line-height:1.5;">当前</span>
                    @endif
                </span>
                <span style="font-size:12px;color:#6b7280;line-height:1.4;">{{ $card['desc'] }}</span>
            </span>
        </label>
    @endforeach
</div>
