import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:material_ui/material_ui.dart';
import 'package:tkthouse_mobile/src/core/providers.dart';
import 'package:tkthouse_mobile/src/core/storage/token_storage.dart';
import 'package:tkthouse_mobile/src/features/staff/application/staff_controllers.dart';
import 'package:tkthouse_mobile/src/features/staff/presentation/staff_camera_view.dart';

import '../support/fake_api.dart';
import '../support/test_app.dart';

/// Stands in for the native camera: tests "show" a QR code by calling [present].
class FakeCamera {
  ValueChanged<String>? _onCode;
  ValueChanged<bool>? _onProblem;
  bool denied = false;

  void present(String code) => _onCode!(code);

  Widget build(BuildContext context, {required ValueChanged<String> onCode, required ValueChanged<bool> onCameraProblem}) {
    _onCode = onCode;
    _onProblem = onCameraProblem;
    if (denied) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _onProblem?.call(true));
      return const Center(child: Text('camera denied (fake)', key: Key('fake-camera-denied')));
    }
    return const ColoredBox(key: Key('fake-camera'), color: Colors.black);
  }
}

Map<String, Object?> staffEvent(int id, String name) => {'id': id, 'name': name, 'date': '2026-12-31', 'time': '21:00', 'location': 'Synthetic Hall'};

/// Staff API stubs with synthetic values.
void stubStaff(FakeApiAdapter api, {List<Map<String, Object?>>? events}) {
  api.on('POST staff/auth/login', {'data': {'token': 'staff-token', 'token_type': 'Bearer', 'expires_at': '2026-12-12T08:00:00+00:00', 'staff': {'name': 'Door Staff'}}});
  api.on('GET staff/me', {'data': {'name': 'Door Staff', 'events': events ?? [staffEvent(7, 'Synthetic Night'), staffEvent(8, 'Second Stage')], 'token_expires_at': '2026-12-12T08:00:00+00:00'}});
  api.on('POST staff/auth/logout', {'data': {'signed_out': true}});
}

Map<String, Object?> scanBody(String result, {bool? admitted, bool? canCheckIn, Map<String, Object?>? ticket}) => {
      'data': {
        'result': result,
        'admitted': admitted ?? result == 'admitted',
        'can_check_in': canCheckIn ?? result == 'ready',
        'ticket': ticket ??
            (result == 'not_found'
                ? null
                : {
                    'ticket_number': '00012300401',
                    'holder_name': 'Synthetic Guest',
                    'ticket_type': 'VIP',
                    'event_name': 'Synthetic Night',
                    'status': result == 'refunded' ? 'refunded' : (result == 'canceled' ? 'canceled' : (result == 'ready' ? 'not_checked_in' : 'checked_in')),
                    'checked_in_at': result == 'ready' ? null : '2026-12-11T20:15:00+00:00',
                    'refund_note': result == 'refunded' ? 'Refunded on 10 Dec.' : null,
                  }),
      },
    };

/// Overrides that give the staff module its own token store and the test's fake network.
List<Override> staffOverrides(FakeApiAdapter api, MemoryTokenStorage staffStorage, FakeCamera camera) => [
      apiAdapterProvider.overrideWithValue(api),
      staffTokenStorageProvider.overrideWithValue(staffStorage),
      staffCameraViewProvider.overrideWithValue(camera.build),
    ];

ProviderContainer staffContainer(HttpClientAdapter api, {String? staffToken, MemoryTokenStorage? customer}) {
  final c = ProviderContainer(overrides: [
    appConfigProvider.overrideWithValue(testConfig),
    apiAdapterProvider.overrideWithValue(api),
    tokenStorageProvider.overrideWithValue(customer ?? MemoryTokenStorage('customer-token')),
    staffTokenStorageProvider.overrideWithValue(MemoryTokenStorage(staffToken)),
  ], retry: (_, _) => null);
  return c;
}
