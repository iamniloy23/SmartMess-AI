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
        const SnackBar(content: Text('Enter your login details and password.')),
      );
      return;
    }

    setState(() => _loading = true);
    try {
      final result = await smartMessApi.login(
        _identity.text.trim(),
        _password.text,
      );
      final user = Map<String, dynamic>.from(result['user'] as Map);
      final requiredRole = _role == 'Student' ? 'student' : 'guard';
      if (user['role'] != requiredRole) {
        await smartMessApi.clearToken();
        throw Exception(
          'This account belongs to \${user['role']}. Please select the correct role.',
        );
      }

      if (_role == 'Security Guard') {
        if (!mounted) return;
        Navigator.of(context).pushReplacement(
          MaterialPageRoute(builder: (_) => GuardPage(onLogout: _logout)),
        );
      } else {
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
          SnackBar(content: Text('Login failed: $error')),
        );
      }
    } finally {
      if (mounted) setState(() => _loading = false);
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
                    const Text(
                      'SmartMess AI',
                      style: TextStyle(
                        fontSize: 34,
                        fontWeight: FontWeight.w800,
                        color: Color(0xFF0D352B),
                      ),
                    ),
                    const SizedBox(height: 8),
                    const Text(
                      'Smarter mess management. Brighter student life.',
                      style: TextStyle(fontSize: 16, color: Color(0xFF66756F)),
                    ),
                    const SizedBox(height: 30),
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(20),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            DropdownButtonFormField<String>(
                              initialValue: _role,
                              decoration: const InputDecoration(labelText: 'Continue as'),
                              items: const [
                                DropdownMenuItem(value: 'Student', child: Text('Student')),
                                DropdownMenuItem(value: 'Security Guard', child: Text('Security Guard')),
                              ],
                              onChanged: (v) => setState(() => _role = v ?? 'Student'),
                            ),
                            const SizedBox(height: 16),
                            TextField(
                              controller: _identity,
                              decoration: InputDecoration(
                                labelText: _role == 'Student'
                                    ? 'Login ID / Email / Phone Number'
                                    : 'Guard ID / Email / Phone Number',
                                prefixIcon: const Icon(Icons.person_outline),
                              ),
                            ),
                            const SizedBox(height: 14),
                            TextField(
                              controller: _password,
                              obscureText: true,
                              decoration: const InputDecoration(
                                labelText: 'Password',
                                prefixIcon: Icon(Icons.lock_outline),
                              ),
                            ),
                            const SizedBox(height: 20),
                            FilledButton(
                              onPressed: _loading ? null : _login,
                              child: Text(_loading ? 'Signing in...' : 'Log in'),
                            ),
                            if (_role == 'Student') ...[
                              const SizedBox(height: 10),
                              OutlinedButton(
                                onPressed: () => Navigator.push(
                                  context,
                                  MaterialPageRoute(builder: (_) => const RegisterPage()),
                                ),
                                child: const Text('Create account'),
                              ),
                            ],
                            TextButton(
                              onPressed: () => Navigator.push(
                                context,
                                MaterialPageRoute(builder: (_) => const ForgotPasswordPage()),
                              ),
                              child: const Text('Forgot password?'),
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 22),
                    const Text(
                      'Guards and kitchen staff sign in with the ID given by their manager.',
                      style: TextStyle(color: Color(0xFF66756F)),
                    ),
                    const SizedBox(height: 30),
                  ],
                ),
              ),
            ),
          ),
        ),
      );
}

class RegisterPage extends StatefulWidget {
  const RegisterPage({super.key});
  @override
  State<RegisterPage> createState() => _RegisterPageState();
}

class _RegisterPageState extends State<RegisterPage> {
  bool _loading = false;
  bool _verificationStep = false;
  final _name = TextEditingController();
  final _id = TextEditingController();
  final _phone = TextEditingController();
  final _email = TextEditingController();
  final _password = TextEditingController();
  final _otp = TextEditingController();
  String _verificationMethod = 'email';
  String? _challengeId;
  String _maskedDestination = '';

  @override
  void dispose() {
    _name.dispose();
    _id.dispose();
    _phone.dispose();
    _email.dispose();
    _password.dispose();
    _otp.dispose();
    super.dispose();
  }

  Future<void> _register() async {
    if (_name.text.trim().isEmpty ||
        _id.text.trim().isEmpty ||
        _password.text.isEmpty) {
      _showMessage('Name, Student ID and password are required.');
      return;
    }
    if (_password.text.length < 8) {
      _showMessage('Password must contain at least 8 characters.');
      return;
    }
    if (_email.text.trim().isEmpty && _phone.text.trim().isEmpty) {
      _showMessage('Enter an email address or phone number.');
      return;
    }
    if (_verificationMethod == 'email' && _email.text.trim().isEmpty) {
      _showMessage('Enter the email address you want to verify.');
      return;
    }
    if (_verificationMethod == 'phone' && _phone.text.trim().isEmpty) {
      _showMessage('Enter the phone number you want to verify.');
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
        verificationMethod: _verificationMethod,
      );
      if (!mounted) return;
      setState(() {
        _challengeId = result['challenge_id']?.toString();
        _maskedDestination = result['masked_destination']?.toString() ?? '';
        _verificationStep = true;
      });
    } catch (error) {
      _showMessage('Could not send verification code: $error');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _verify() async {
    if (_challengeId == null || _otp.text.trim().length != 6) {
      _showMessage('Enter the six-digit verification code.');
      return;
    }
    setState(() => _loading = true);
    try {
      final result = await smartMessApi.verifyRegistration(
        challengeId: _challengeId!,
        otp: _otp.text.trim(),
      );
      final user = Map<String, dynamic>.from(result['user'] as Map);
      if (!mounted) return;
      Navigator.of(context).pushAndRemoveUntil(
        MaterialPageRoute(
          builder: (_) => StudentShell(
            user: user,
            membership: null,
            onLogout: _logout,
          ),
        ),
        (route) => false,
      );
    } catch (error) {
      _showMessage('Could not verify account: $error');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _showMessage(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Create account')),
        body: ListView(
          padding: const EdgeInsets.all(22),
          children: [
            if (!_verificationStep) ...[
              _field('Full name', _name),
              const SizedBox(height: 12),
              _field('Student ID / Login ID', _id),
              const SizedBox(height: 12),
              _field('Phone number', _phone),
              const SizedBox(height: 12),
              _field('Email address', _email),
              const SizedBox(height: 12),
              _field('Password (at least 8 characters)', _password, obscure: true),
              const SizedBox(height: 16),
              DropdownButtonFormField<String>(
                initialValue: _verificationMethod,
                decoration: const InputDecoration(
                  labelText: 'Send verification code to',
                ),
                items: const [
                  DropdownMenuItem(value: 'email', child: Text('Email')),
                  DropdownMenuItem(value: 'phone', child: Text('Phone')),
                ],
                onChanged: (value) => setState(() => _verificationMethod = value ?? 'email'),
              ),
              const SizedBox(height: 20),
              FilledButton(
                onPressed: _loading ? null : _register,
                child: Text(_loading ? 'Sending code...' : 'Continue'),
              ),
              const SizedBox(height: 12),
              const Text(
                'Your account will be created after you verify your email or phone number.',
                style: TextStyle(color: Color(0xFF66756F)),
              ),
            ] else ...[
              const Icon(Icons.mark_email_read_outlined, size: 48, color: Color(0xFF08765B)),
              const SizedBox(height: 12),
              const Text(
                'Verify your contact',
                style: TextStyle(fontSize: 22, fontWeight: FontWeight.bold),
              ),
              const SizedBox(height: 8),
              Text('Enter the six-digit code sent to $_maskedDestination.'),
              const SizedBox(height: 18),
              TextField(
                controller: _otp,
                keyboardType: TextInputType.number,
                maxLength: 6,
                decoration: const InputDecoration(
                  labelText: 'Verification code',
                  prefixIcon: Icon(Icons.password),
                ),
              ),
              const SizedBox(height: 12),
              FilledButton(
                onPressed: _loading ? null : _verify,
                child: Text(_loading ? 'Verifying...' : 'Verify and create account'),
              ),
            ],
          ],
        ),
      );
}

class ForgotPasswordPage extends StatefulWidget {
  const ForgotPasswordPage({super.key});
  @override
  State<ForgotPasswordPage> createState() => _ForgotPasswordPageState();
}

class _ForgotPasswordPageState extends State<ForgotPasswordPage> {
  final _identity = TextEditingController();
  final _otp = TextEditingController();
  final _newPassword = TextEditingController();
  String _method = 'email';
  String? _challengeId;
  bool _loading = false;

  @override
  void dispose() {
    _identity.dispose();
    _otp.dispose();
    _newPassword.dispose();
    super.dispose();
  }

  Future<void> _requestCode() async {
    if (_identity.text.trim().isEmpty) {
      _message('Enter your Login ID, email or phone number.');
      return;
    }
    setState(() => _loading = true);
    try {
      final result = await smartMessApi.requestPasswordReset(
        identity: _identity.text.trim(),
        method: _method,
      );
      if (!mounted) return;
      setState(() => _challengeId = result['challenge_id']?.toString());
      _message(result['message']?.toString() ?? 'Check your recovery contact.');
    } catch (error) {
      _message('Could not request password reset: $error');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _resetPassword() async {
    if (_challengeId == null || _otp.text.trim().length != 6) {
      _message('Enter the six-digit verification code.');
      return;
    }
    if (_newPassword.text.length < 8) {
      _message('New password must contain at least 8 characters.');
      return;
    }
    setState(() => _loading = true);
    try {
      await smartMessApi.resetPassword(
        challengeId: _challengeId!,
        otp: _otp.text.trim(),
        newPassword: _newPassword.text,
      );
      if (!mounted) return;
      _message('Password reset successfully. Please log in with your new password.');
      Navigator.of(context).pop();
    } catch (error) {
      _message('Could not reset password: $error');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _message(String message) {
    if (mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Forgot password')),
        body: ListView(
          padding: const EdgeInsets.all(22),
          children: [
            const Text(
              'Recover your account using the email address or phone number linked to it.',
              style: TextStyle(color: Color(0xFF66756F)),
            ),
            const SizedBox(height: 18),
            _field('Login ID / Email / Phone Number', _identity),
            const SizedBox(height: 14),
            DropdownButtonFormField<String>(
              initialValue: _method,
              decoration: const InputDecoration(labelText: 'Send OTP by'),
              items: const [
                DropdownMenuItem(value: 'email', child: Text('Email')),
                DropdownMenuItem(value: 'phone', child: Text('Phone')),
              ],
              onChanged: _challengeId == null
                  ? (value) => setState(() => _method = value ?? 'email')
                  : null,
            ),
            const SizedBox(height: 18),
            if (_challengeId == null)
              FilledButton(
                onPressed: _loading ? null : _requestCode,
                child: Text(_loading ? 'Sending code...' : 'Send verification code'),
              )
            else ...[
              TextField(
                controller: _otp,
                keyboardType: TextInputType.number,
                maxLength: 6,
                decoration: const InputDecoration(labelText: 'Six-digit verification code'),
              ),
              const SizedBox(height: 12),
              TextField(
                controller: _newPassword,
                obscureText: true,
                decoration: const InputDecoration(labelText: 'New password (at least 8 characters)'),
              ),
              const SizedBox(height: 18),
              FilledButton(
                onPressed: _loading ? null : _resetPassword,
                child: Text(_loading ? 'Updating password...' : 'Reset password'),
              ),
            ],
          ],
        ),
      );
}
Widget _field(String label, TextEditingController c, {bool obscure = false}) =>
    TextField(
        controller: c,
        obscureText: obscure,
        decoration: InputDecoration(labelText: label));
