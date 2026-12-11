#!/usr/bin/env python3
"""Builds mobile/assets/demo/api_snapshot.json for the OFFLINE DEMO build.

Event content (titles, dates, venues, descriptions, line-ups, house rules, posters and the listed ticket options) is
copied from the public TKT House event pages named in events_source.json, as they were on the retrieval date. It is a
frozen snapshot: prices and availability in the demo do not change with the website.

Identifiers are demo-only (events 9000xx, ticket types 9100xx, slugs prefixed "demo-") so nothing can be mistaken for,
or sent to, a production record. Account data is synthetic (@example.test) and QR payloads are DEMO-NOT-VALID-*.

Run:  python3 -I tool/demo_fixtures/build_snapshot.py   (from mobile/)
"""
import html
import json
import pathlib

HERE = pathlib.Path(__file__).resolve().parent
OUT = HERE.parent.parent / 'assets' / 'demo' / 'api_snapshot.json'
SRC = json.loads((HERE / 'events_source.json').read_text(encoding='utf-8'))
CUR = 'EGP'
TZ = 'Africa/Cairo'
PLACED = '2026-12-01T19:30:00+02:00'


def money(v):
    return None if v is None else {'amount': f'{float(v):.2f}', 'currency': CUR}


def pagination(items, per_page=12):
    n = len(items)
    return {
        'data': items,
        'links': {'first': None, 'last': None, 'prev': None, 'next': None},
        'meta': {'current_page': 1, 'from': 1 if n else None, 'last_page': 1,
                 'links': [{'url': None, 'label': '&laquo; Previous', 'page': None, 'active': False},
                           {'url': None, 'label': '1', 'page': 1, 'active': True},
                           {'url': None, 'label': 'Next &raquo;', 'page': None, 'active': False}],
                 'path': None, 'per_page': per_page, 'to': n or None, 'total': n},
    }


def ticket_types(ev):
    out, next_id = [], 910000 + (ev['demo_id'] - 900000) * 100 + 1
    offer = ev.get('offer') or {}
    for name, current, original in ev.get('available', []):
        discounted = original is not None
        out.append({
            'id': next_id, 'name': name,
            'label': offer.get('label') if discounted else None,
            'description': None,
            'color': '#ffc107' if discounted else '#0d6efd',
            'status': 'available', 'is_available': True,
            'price': money(original if discounted else current), 'current_price': money(current),
            'discount': {'type': 'fixed', 'label': None, 'ends_at': offer.get('ends_at')} if discounted else None,
            'is_couple': False, 'gender': None,
            'quantity': {'min': 1, 'max': ev['max_per_order'], 'step': 1},
        })
        next_id += 1
    for name, price in ev.get('sold_out', []):
        couple = 'Couples' in name
        gender = 'female' if 'Female' in name else ('male' if 'Male' in name else None)
        out.append({
            'id': next_id, 'name': name, 'label': None, 'description': None, 'color': '#6c757d',
            'status': 'sold_out', 'is_available': False,
            'price': money(price), 'current_price': money(price), 'discount': None,
            'is_couple': couple, 'gender': gender,
            'quantity': {'min': 2 if couple else 1, 'max': 0, 'step': 2 if couple else 1},
        })
        next_id += 1
    return out


def summary(ev, types):
    bookable = ev['status'] == 'upcoming' and any(t['is_available'] for t in types)
    prices = [float(t['current_price']['amount']) for t in types if t['is_available']]
    return {
        'id': ev['demo_id'], 'slug': ev['demo_slug'], 'name': ev['name'], 'status': ev['status'],
        'is_bookable': bookable, 'is_sold_out': bool(types) and not any(t['is_available'] for t in types),
        'starts_on': ev['starts_on'], 'start_time': ev['start_time'], 'ends_on': ev['ends_on'],
        'date_label': ev['date_label'], 'timezone': TZ, 'location': ev['location'],
        'cover_image_url': f"demo-asset:{ev['poster']}", 'banner_image_url': None,
        'price_from': money(min(prices)) if prices else None,
    }


def short_event(s):
    return {k: s[k] for k in ('id', 'slug', 'name', 'status', 'starts_on', 'start_time', 'ends_on', 'date_label', 'location', 'cover_image_url')}


def detail(ev, s, types):
    paras = ev['description']
    return {**s,
            'description_html': ''.join(f'<p>{html.escape(p)}</p>' for p in paras),
            'description_text': '\n'.join(paras),
            'house_rules': ev['house_rules'], 'map_url': None, 'venue_map_url': None,
            'requires_booking_approval': False, 'gallery': [],
            'lineup': [{'id': ev['demo_id'] * 10 + i, 'artist_name': n, 'image_url': None, 'instagram': ig,
                        'performance_date': None, 'performance_time': None} for i, (n, ig) in enumerate(ev['lineup'], 1)],
            'ticket_types': types, 'fees': [], 'share_url': None}


def main():
    snap, events = {}, []
    for ev in SRC['events']:
        types = ticket_types(ev)
        s = summary(ev, types)
        events.append((ev, s, types))
        snap[f"GET events/{ev['demo_slug']}"] = {'data': detail(ev, s, types)}
    upcoming = [s for _, s, _ in events if s['status'] == 'upcoming']
    previous = [s for _, s, _ in events if s['status'] != 'upcoming']
    snap['GET events?when=upcoming&page=1&per_page=12'] = pagination(upcoming)
    snap['GET events?when=previous&page=1&per_page=12'] = pagination(previous)
    snap['GET events/featured'] = {'data': upcoming}

    # ---- synthetic account history, using only categories/prices listed for OTHER LAND
    ol, ols, oltypes = events[0]
    by_name = {t['name']: t for t in oltypes}
    buyer = {'name': 'Demo Customer', 'email': 'demo.customer@example.test', 'phone': '+201000000001'}
    friend = {'name': 'Sample Friend', 'email': 'guest1@example.test', 'phone': '+201000000003'}

    def order(number, status, filt, type_name, holders, ticket_ids):
        t = by_name[type_name]
        unit = float(t['current_price']['amount'])
        total = money(unit * len(holders))
        paid = status == 'paid'
        tickets = []
        for i, (h, tid) in enumerate(zip(holders, ticket_ids), 1):
            tickets.append({
                'id': tid, 'ticket_type': type_name, 'holder_name': h['name'], 'status': 'valid', 'checked_in_at': None,
                'relationship': ['buyer'], 'order_number': number, 'price': t['current_price'], 'event': short_event(ols),
                'qr': {'state': 'visible', 'reason': None, 'available_at': None}, 'issued_at': PLACED,
            }) if paid else None
        head = {
            'order_number': number, 'status': status, 'status_label': status.capitalize(),
            'status_variant': 'success' if paid else 'danger',
            'payment_status': {'label': 'Paid', 'variant': 'success'} if paid else {'label': 'Not paid', 'variant': 'default'},
            'placed_at': PLACED, 'paid_at': PLACED if paid else None, 'payment_deadline_at': None,
            'payment_overdue': False, 'can_pay': False, 'event': short_event(ols),
            'tickets_count': len(holders), 'people_count': len(holders), 'total': total,
        }
        full = {**head,
                'pricing': {'subtotal': total, 'discount': None, 'promo_code': None, 'fees': [], 'total': total},
                'payment_method': 'Card (demo simulator — no real payment)',
                'items': [{'ticket_type': type_name, 'quantity': 1, 'unit_price': t['current_price'],
                           'line_total': t['current_price'], 'holder': h} for h in holders],
                'tickets': tickets, 'invoice_available': paid}
        return filt, head, full, tickets

    orders = [
        order('9100000001', 'paid', 'paid', 'VIP - 2 Days Pass', [buyer, friend],
              ['de300000-0000-4000-8000-000000000001', 'de300000-0000-4000-8000-000000000002']),
        order('9100000002', 'canceled', 'canceled', 'Party animals - Day 01 Pass - 31 December', [buyer], []),
    ]
    for st in ['all', 'paid', 'pending', 'failed', 'canceled', 'refunded']:
        snap[f'GET me/orders?status={st}&page=1'] = pagination([h for f, h, _, _ in orders if st == 'all' or f == st])
    for _, h, full, _ in orders:
        snap[f"GET me/orders/{h['order_number']}"] = {'data': full}
    all_tickets = [t for *_, ts in orders for t in ts]
    snap['GET me/tickets?when=upcoming'] = {'data': all_tickets, 'meta': {'total': len(all_tickets), 'when': 'upcoming'}}
    snap['GET me/tickets?when=past'] = {'data': [], 'meta': {'total': 0, 'when': 'past'}}
    snap['GET me/tickets?when=all'] = {'data': all_tickets, 'meta': {'total': len(all_tickets), 'when': 'all'}}
    for i, t in enumerate(all_tickets, 1):
        emails = {buyer['name']: buyer['email'], friend['name']: friend['email']}
        snap[f"GET me/tickets/{t['id']}"] = {'data': {**t, 'holder_email': emails[t['holder_name']],
                                                      'qr': {**t['qr'], 'payload': f'DEMO-NOT-VALID-{i:04d}', 'format': 'qr_code'}}}
    snap['GET me'] = {'data': {'id': 1, **buyer, 'email_verified': False, 'has_password': True, 'avatar_url': None,
                               'created_at': '2026-11-01T12:00:00+02:00',
                               'stats': {'orders': len(orders), 'tickets': len(all_tickets)}}}
    OUT.write_text(json.dumps(snap, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
    print(f'wrote {OUT} ({len(snap)} responses)')


if __name__ == '__main__':
    main()
