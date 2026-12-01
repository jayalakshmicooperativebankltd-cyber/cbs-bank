package `in`.jayalakshmi.smsrelay

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import org.json.JSONObject
import java.net.URI
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

data class RelaySettings(
    val baseUrl: String,
    val deviceCode: String,
    val apiSecret: String,
    val sender: String,
    val enabled: Boolean
)

/** Credentials encrypted with a non-exportable Android Keystore AES/GCM key. */
object RelayConfig {
    private const val PREF = "jlk_sms_relay_v1"
    private const val KEY = "encrypted_settings"
    private const val ALIAS = "jlk_sms_relay_aes_v1"

    private fun key(): SecretKey {
        val store = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (store.getKey(ALIAS, null) as? SecretKey)?.let { return it }
        val generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        generator.init(
            KeyGenParameterSpec.Builder(
                ALIAS, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT
            ).setKeySize(256)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .build()
        )
        return generator.generateKey()
    }

    @Synchronized
    fun save(context: Context, settings: RelaySettings) {
        validate(settings)
        val obj = JSONObject()
            .put("base", settings.baseUrl.trimEnd('/'))
            .put("code", settings.deviceCode.uppercase())
            .put("secret", settings.apiSecret.lowercase())
            .put("sender", settings.sender.uppercase())
            .put("enabled", settings.enabled)
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, key())
        val data = cipher.doFinal(obj.toString().toByteArray(Charsets.UTF_8))
        val packed = cipher.iv + data
        context.getSharedPreferences(PREF, Context.MODE_PRIVATE)
            .edit().putString(KEY, Base64.encodeToString(packed, Base64.NO_WRAP)).commit()
    }

    @Synchronized
    fun load(context: Context): RelaySettings? {
        val packed = context.getSharedPreferences(PREF, Context.MODE_PRIVATE)
            .getString(KEY, null) ?: return null
        return try {
            val bytes = Base64.decode(packed, Base64.NO_WRAP)
            if (bytes.size < 29) return null
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.DECRYPT_MODE, key(), GCMParameterSpec(128, bytes.copyOfRange(0, 12)))
            val obj = JSONObject(String(cipher.doFinal(bytes.copyOfRange(12, bytes.size)), Charsets.UTF_8))
            RelaySettings(
                obj.getString("base"), obj.getString("code"), obj.getString("secret"),
                obj.getString("sender"), obj.optBoolean("enabled", false)
            )
        } catch (_: Exception) { null }
    }

    fun disable(context: Context) {
        val settings = load(context) ?: return
        save(context, settings.copy(enabled = false))
    }

    private fun validate(s: RelaySettings) {
        val url = URI(s.baseUrl.trim())
        require(url.scheme.equals("https", true)) { "CBS URL must use HTTPS" }
        require(!url.host.isNullOrBlank() && url.userInfo == null && url.query == null && url.fragment == null) {
            "Enter a valid HTTPS CBS API URL"
        }
        require(url.host.lowercase() !in listOf("localhost", "127.0.0.1", "0.0.0.0") &&
            !url.host.startsWith("192.168.") && !url.host.startsWith("10.")) {
            "Use a publicly reachable, TLS-secured CBS API host; not PC localhost/LAN HTTP"
        }
        require(s.deviceCode.matches(Regex("[a-fA-F0-9]{32}"))) { "Device code must be 32 hex characters" }
        require(s.apiSecret.matches(Regex("[a-fA-F0-9]{64}"))) { "API secret must be 64 hex characters" }
        require(s.sender.matches(Regex("[A-Za-z0-9-]{3,48}"))) { "Invalid SMS sender ID" }
    }
}
