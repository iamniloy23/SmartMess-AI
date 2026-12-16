import 'package:flutter/material.dart';
import 'api_client.dart';
import 'student_pages.dart';
import 'guard_page.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const SmartMessApp());
}

class SmartMessApp extends StatelessWidget {
  const SmartMessApp({
    super.key,
    this.restoreSession = true,
  });

  final bool restoreSession;

  @override
  Widget build(BuildContext context) {
    const seed = Color(0xFF08765B);
    return MaterialApp(
      title: 'SmartMess AI',
      debugShowCheckedModeBanner: false,
      theme: ThemeData(
        useMaterial3: true,
        colorScheme:
            ColorScheme.fromSeed(seedColor: seed, brightness: Brightness.light),
        scaffoldBackgroundColor: const Color(0xFFF2F7F5),
        appBarTheme: const AppBarTheme(
          backgroundColor: Color(0xFFF2F7F5),
          foregroundColor: Color(0xFF142923),
          elevation: 0,
          centerTitle: false,
          titleTextStyle: TextStyle(
              fontSize: 22,
              fontWeight: FontWeight.w700,
              color: Color(0xFF142923)),
        ),
        cardTheme: CardThemeData(
          color: Colors.white,
          elevation: 0,
          shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(18),
              side: const BorderSide(color: Color(0xFFE1E9E6))),
          margin: EdgeInsets.zero,
        ),
        inputDecorationTheme: InputDecorationTheme(
          filled: true,
          fillColor: Colors.white,
          border: OutlineInputBorder(
              borderRadius: BorderRadius.circular(14),
              borderSide: const BorderSide(color: Color(0xFFBCC8C3))),
          enabledBorder: OutlineInputBorder(
              borderRadius: BorderRadius.circular(14),
              borderSide: const BorderSide(color: Color(0xFFBCC8C3))),
          focusedBorder: OutlineInputBorder(
              borderRadius: BorderRadius.circular(14),
              borderSide: const BorderSide(color: seed, width: 1.8)),
          contentPadding:
              const EdgeInsets.symmetric(horizontal: 16, vertical: 15),
        ),
        filledButtonTheme: FilledButtonThemeData(
          style: FilledButton.styleFrom(
              backgroundColor: seed,
              foregroundColor: Colors.white,
              minimumSize: const Size.fromHeight(50),
              shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(13)),
              textStyle:
                  const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
        ),
        outlinedButtonTheme: OutlinedButtonThemeData(
          style: OutlinedButton.styleFrom(
              foregroundColor: seed,
              minimumSize: const Size.fromHeight(48),
              side: const BorderSide(color: seed, width: 1.5),
              shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(13)),
              textStyle:
                  const TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
        ),
      ),
      home: AuthGate(restoreSession: restoreSession),
    );
  }
}


/// Restores a saved session before deciding which app screen to show.
class AuthGate extends StatefulWidget {
  const AuthGate({
    super.key,
    this.restoreSession = true,
  });

  final bool restoreSession;

  @override
  State<AuthGate> createState() => _AuthGateState();
}

class _AuthGateState extends State<AuthGate> {
  Widget? _destination;
  bool _loading = true;
  String? _restoreError;

  @override
  void initState() {
    super.initState();

    if (widget.restoreSession) {
      _restoreSession();
    } else {
      _loading = false;
      _destination = const LoginPage();
    }
  }

  Future<void> _restoreSession() async {
    if (mounted) {
      setState(() {
        _loading = true;
        _restoreError = null;
      });
    }

    try {
      await smartMessApi.restoreToken();

      if (smartMessApi.token == null || smartMessApi.token!.isEmpty) {
        _showDestination(const LoginPage());
        return;
      }

      final profile = await smartMessApi.get('/me');
      final rawUser = profile['user'];

      if (rawUser is! Map) {
        throw const FormatException('The server returned an invalid user profile.');
      }

      final user = Map<String, dynamic>.from(rawUser);
      final rawMembership = profile['membership'];
      final membership = rawMembership is Map
          ? Map<String, dynamic>.from(rawMembership)
          : null;

      final role = user['role']?.toString();
      late final Widget destination;

      if (role == 'student') {
        destination = StudentShell(
          user: user,
          membership: membership,
          onLogout: _logout,
        );
      } else if (role == 'guard') {
        destination = GuardPage(onLogout: _logout);
      } else {
        await smartMessApi.clearToken();
        destination = const LoginPage();
      }

      _showDestination(destination);
    } on SmartMessApiException catch (error) {
      if (error.statusCode == 401 || error.statusCode == 403) {
        await smartMessApi.clearToken();
        _showDestination(const LoginPage());
      } else {
        _showRestoreError();
      }
    } catch (_) {
      _showRestoreError();
    }
  }

  void _showDestination(Widget destination) {
    if (!mounted) return;
    setState(() {
      _destination = destination;
      _restoreError = null;
      _loading = false;
    });
  }

  void _showRestoreError() {
    if (!mounted) return;
    setState(() {
      _restoreError =
          'We could not connect to SmartMess to restore your session. '
          'Check your internet connection and try again.';
      _loading = false;
    });
  }

  Future<void> _startLoginAgain() async {
    try {
      await smartMessApi.clearToken();
    } catch (_) {
      // Continue to the login screen even if secure storage reports an error.
    }
    _showDestination(const LoginPage());
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) {
      return const Scaffold(
        body: Center(
          child: CircularProgressIndicator(),
        ),
      );
    }

    if (_restoreError != null) {
      return Scaffold(
        body: SafeArea(
          child: Center(
            child: Padding(
              padding: const EdgeInsets.all(26),
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 420),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    const Icon(
                      Icons.cloud_off_outlined,
                      size: 46,
                      color: Color(0xFF687771),
                    ),
                    const SizedBox(height: 16),
                    const Text(
                      'Unable to restore your session',
                      style: TextStyle(
                        fontSize: 20,
                        fontWeight: FontWeight.bold,
                      ),
                      textAlign: TextAlign.center,
                    ),
                    const SizedBox(height: 8),
                    Text(
                      _restoreError!,
                      textAlign: TextAlign.center,
                    ),
                    const SizedBox(height: 20),
                    FilledButton(
                      onPressed: _restoreSession,
                      child: const Text('Try again'),
                    ),
                    TextButton(
                      onPressed: _startLoginAgain,
                      child: const Text('Back to login'),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      );
    }

    return _destination ?? const LoginPage();
  }
}

Future<void> _logout(BuildContext context) async {
  try {
    await smartMessApi.logout();
  } catch (_) {
    // The local token is cleared even when the server cannot be reached.
  }

  if (!context.mounted) return;

  Navigator.of(context).pushAndRemoveUntil(
    MaterialPageRoute(builder: (_) => const LoginPage()),
    (route) => false,
  );
}

class LoginPage extends StatefulWidget {
  const LoginPage({super.key});
  @override
  State<LoginPage> createState() => _LoginPageState();
}

class _LoginPageState extends State<LoginPage> {
  final _identity = TextEditingController();
  final _password = TextEditingController();

  String _role = 'Student';
  bool _loading = false;

  @override
  void dispose() {
    _identity.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _login() async {
    if (_identity.text.trim().isEmpty || _password.text.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Enter your ID/email and password.'),
        ),
      );
      return;
    }

    setState(() => _loading = true);

    try {
      // Authenticate through the real PHP API.
      final result = await smartMessApi.login(
        _identity.text.trim(),
        _password.text,
      );

      final user = Map<String, dynamic>.from(
        result['user'] as Map,
      );

      final requiredRole = _role == 'Student' ? 'student' : 'guard';

      // Prevent a user from entering the wrong role interface.
      if (user['role'] != requiredRole) {
        await smartMessApi.clearToken();

        throw Exception(
          'This account belongs to ${user['role']}. '
          'Please select the correct role.',
        );
      }

      if (_role == 'Security Guard') {
        if (!mounted) return;

        Navigator.of(context).pushReplacement(
          MaterialPageRoute(
            builder: (_) => GuardPage(onLogout: _logout),
          ),
        );
      } else {
        // Get the student's current profile and membership.
        final profile = await smartMessApi.get('/me');

        final rawMembership = profile['membership'];

        final membership = rawMembership is Map
            ? Map<String, dynamic>.from(rawMembership)
            : null;

        if (!mounted) return;

        Navigator.of(context).pushReplacement(
          MaterialPageRoute(
            builder: (_) => StudentShell(
              user: user,
              membership: membership,
              onLogout: _logout,
            ),
          ),
        );
      }
    } catch (error) {
      await smartMessApi.clearToken();
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text('Login failed: $error'),
          ),
        );
      }
    } finally {
      if (mounted) {
        setState(() => _loading = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        body: SafeArea(
            child: Center(
                child: SingleChildScrollView(
                    padding: const EdgeInsets.all(26),
                    child: ConstrainedBox(
                      constraints: const BoxConstraints(maxWidth: 520),
                      child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            const SizedBox(height: 36),
                            const Text('SmartMess AI',
                                style: TextStyle(
                                    fontSize: 34,
                                    fontWeight: FontWeight.w800,
                                    color: Color(0xFF0D352B))),
                            const SizedBox(height: 8),
                            const Text(
                                'Smarter mess management. Brighter student life.',
                                style: TextStyle(
                                    fontSize: 16, color: Color(0xFF66756F))),
                            const SizedBox(height: 30),
                            Card(
                                child: Padding(
                                    padding: const EdgeInsets.all(20),
                                    child: Column(
                                        crossAxisAlignment:
                                            CrossAxisAlignment.stretch,
                                        children: [
                                          DropdownButtonFormField<String>(
                                              initialValue: _role,
                                              decoration: const InputDecoration(
                                                  labelText: 'Continue as'),
                                              items: const [
                                                DropdownMenuItem(
                                                    value: 'Student',
                                                    child: Text('Student')),
                                                DropdownMenuItem(
                                                    value: 'Security Guard',
                                                    child:
                                                        Text('Security Guard'))
                                              ],
                                              onChanged: (v) => setState(() =>
                                                  _role = v ?? 'Student')),
                                          const SizedBox(height: 16),
                                          TextField(
                                              controller: _identity,
                                              decoration: InputDecoration(
                                                  labelText: _role == 'Student'
                                                      ? 'Email or Student ID'
                                                      : 'Guard ID',
                                                  prefixIcon: const Icon(
                                                      Icons.person_outline))),
                                          const SizedBox(height: 14),
                                          TextField(
                                              controller: _password,
                                              obscureText: true,
                                              decoration: const InputDecoration(
                                                  labelText: 'Password',
                                                  prefixIcon: Icon(
                                                      Icons.lock_outline))),
                                          const SizedBox(height: 20),
                                          FilledButton(
                                            onPressed: _loading ? null : _login,
                                            child: Text(_loading
                                                ? 'Signing in...'
                                                : 'Log in'),
                                          ),
                                          if (_role == 'Student') ...[
                                            const SizedBox(height: 10),
                                            OutlinedButton(
                                                onPressed: () => Navigator.push(
                                                    context,
                                                    MaterialPageRoute(
                                                        builder: (_) =>
                                                            const RegisterPage())),
                                                child: const Text(
                                                    'Create account')),
                                          ],
                                          TextButton(
                                              onPressed: () => ScaffoldMessenger
                                                      .of(context)
                                                  .showSnackBar(const SnackBar(
                                                      content: Text(
                                                          'Ask your mess manager to reset your password.'))),
                                              child: const Text(
                                                  'Forgot password?')),
                                        ]))),
                            const SizedBox(height: 22),
                            const Text(
                                'Guards and kitchen staff sign in with the ID given by their manager.',
                                style: TextStyle(color: Color(0xFF66756F))),
                            const SizedBox(height: 30),

                              ]),
                    )))),
      );
}

class RegisterPage extends StatefulWidget {
  const RegisterPage({super.key});
  @override
  State<RegisterPage> createState() => _RegisterPageState();
}

class _RegisterPageState extends State<RegisterPage> {
  bool _loading = false;
    final _name = TextEditingController();
    final _id = TextEditingController();
    final _phone = TextEditingController();
    final _email = TextEditingController();
    final _password = TextEditingController();
  @override
  void dispose() {
    _name.dispose();
    _id.dispose();
    _phone.dispose();
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _register() async {
    if (_name.text.trim().isEmpty ||
        _id.text.trim().isEmpty ||
        _password.text.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Name, Student ID and password are required.'),
        ),
      );
      return;
    }

    setState(() => _loading = true);

    try {
      final result = await smartMessApi.registerStudent(
        fullName: _name.text.trim(),
        loginId: _id.text.trim(),
        email: _email.text.trim().isEmpty ? null : _email.text.trim(),
        phone: _phone.text.trim().isEmpty ? null : _phone.text.trim(),
        password: _password.text,
      );

      final user = Map<String, dynamic>.from(
        result['user'] as Map,
      );

      if (!mounted) return;

      Navigator.of(context).pushReplacement(
        MaterialPageRoute(
          builder: (_) => StudentShell(
            user: user,
            membership: null,
            onLogout: _logout,
          ),
        ),
      );
    } catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text('Registration failed: $error'),
          ),
        );
      }
    } finally {
      if (mounted) {
        setState(() => _loading = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
      appBar: AppBar(title: const Text('Create account')),
      body: ListView(padding: const EdgeInsets.all(22), children: [
        _field('Full name', _name),
        const SizedBox(height: 12),
        _field('Student ID', _id),
        const SizedBox(height: 12),
        _field('Phone', _phone),
        const SizedBox(height: 12),
        _field('Email', _email),
        const SizedBox(height: 12),
        _field('Password', _password, obscure: true),
        const SizedBox(height: 20),
        FilledButton(
          onPressed: _loading ? null : _register,
          child: Text(
            _loading ? 'Creating account...' : 'Create account',
          ),
        ),
        const SizedBox(height: 12),
        const Text('After signing up you can join a mess with its Mess ID.',
            style: TextStyle(color: Color(0xFF66756F))),
      ]));
}

Widget _field(String label, TextEditingController c, {bool obscure = false}) =>
    TextField(
        controller: c,
        obscureText: obscure,
        decoration: InputDecoration(labelText: label));
