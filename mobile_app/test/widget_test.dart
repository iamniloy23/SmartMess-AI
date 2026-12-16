import 'package:flutter_test/flutter_test.dart';
import 'package:smartmess_ai/main.dart';

void main() {
  testWidgets('SmartMess login screen renders', (tester) async {
    await tester.pumpWidget(const SmartMessApp(restoreSession: false));
    expect(find.text('SmartMess AI'), findsOneWidget);
    expect(find.text('Log in'), findsOneWidget);
    expect(find.text('Create account'), findsOneWidget);
  });
}
