package `in`.jayalakshmi.smsrelay

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.pm.PackageManager
import android.os.Bundle
import android.text.InputType
import android.view.ViewGroup
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import android.widget.Toast

/** Owner-only configuration UI. Credentials must be retrieved ONCE from Super Admin. */
class MainActivity : Activity() {
    private lateinit var base: EditText
    private lateinit var device: EditText
    private lateinit var secret: EditText
    private lateinit var sender: EditText
    private lateinit var status: TextView
    private lateinit var config: TextView
    private lateinit var enableBtn: Button
    private val smsPermissionRequest = 401

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val layout = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(32, 28, 32, 30)
        }
        fun title(text: String, size: Float = 15f) = TextView(this).apply {
            this.text = text
            textSize = size
            setPadding(0, 16, 0, 6)
            layout.addView(this)
        }
        fun field(label: String, hint: String, value: String = ""): EditText {
            title(label)
            return EditText(this).also {
                it.setSingleLine(true)
                it.hint = hint
                it.setText(value)
                layout.addView(it, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT))
            }
        }
        val saved = RelayConfig.load(this)
        title("JAYA LAKSHMI — BANK SMS RELAY", 22f)
        title("Savings QR / Bank SMS only. No payment credit is posted by this app.")
        title("Each device requires Super Admin → QR Service → Register SMS Relay Device.")
        base = field("CBS API URL (HTTPS)", "https://api.example.in", saved?.baseUrl.orEmpty())
        device = field("Device Code (32 hexadecimal characters)", "From Super Admin", saved?.deviceCode.orEmpty())
        secret = field("One-time API Secret (64 hex characters)", "Paste the secret from Super Admin")
        secret.inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_PASSWORD
        sender = field("Allowed bank SMS sender ID", "e.g. ICICIB or verified bank sender", saved?.sender.orEmpty())
        config = titleView(layout)
        val save = Button(this).apply {
            text = "Save secure configuration"
            setOnClickListener {
                try {
                    val old = RelayConfig.load(this@MainActivity)
                    val newSecret = secret.text.toString().trim()
                    val reuse = old != null && newSecret.isBlank() &&
                        old.deviceCode.equals(device.text.toString().trim(), ignoreCase = true)
                    val chosen = if (reuse) old!!.apiSecret else newSecret
                    RelayConfig.save(this@MainActivity, RelaySettings(
                        base.text.toString().trim().trimEnd('/'),
                        device.text.toString().trim().uppercase(),
                        chosen.lowercase(), sender.text.toString().trim().uppercase(),
                        old?.enabled ?: false
                    ))
                    secret.setText("")
                    toast("Saved encrypted configuration (no payment credited)")
                    refresh()
                } catch (e: Exception) {
                    error("Cannot save configuration: ${e.message}")
                }
            }
        }
        layout.addView(save)
        val permission = Button(this).apply {
            text = "Grant SMS receiving permission"
            setOnClickListener {
                if (checkSelfPermission(Manifest.permission.RECEIVE_SMS) != PackageManager.PERMISSION_GRANTED)
                    requestPermissions(arrayOf(Manifest.permission.RECEIVE_SMS), smsPermissionRequest)
                else toast("SMS receiving permission already granted")
            }
        }
        layout.addView(permission)
        enableBtn = Button(this).apply {
            setOnClickListener {
                val previous = RelayConfig.load(this@MainActivity)
                if (previous == null) { error("Save device configuration first"); return@setOnClickListener }
                if (checkSelfPermission(Manifest.permission.RECEIVE_SMS) != PackageManager.PERMISSION_GRANTED) {
                    error("Grant SMS permission first"); return@setOnClickListener
                }
                RelayConfig.save(this@MainActivity, previous.copy(enabled = !previous.enabled))
                refresh()
            }
        }
        layout.addView(enableBtn)
        val last = Button(this).apply { text = "Refresh last relay status"; setOnClickListener { refresh() } }
        layout.addView(last)
        status = titleView(layout)
        title("Bank SMS is sent to CBS only as a provisional signal. Bank-signed payment confirmation and unique member matching are still required before savings ledger credit.")
        title("Use only with authorization, staff consent and the correct bank SMS SIM. Sideload/enterprise distribution may be required by Android SMS permission policy.")
        setContentView(ScrollView(this).apply { addView(layout) })
        refresh()
    }

    private fun titleView(layout: LinearLayout): TextView = TextView(this).also {
        it.textSize = 14f
        it.setPadding(0, 14, 0, 14)
        layout.addView(it)
    }

    private fun refresh() {
        val s = RelayConfig.load(this)
        val granted = checkSelfPermission(Manifest.permission.RECEIVE_SMS) == PackageManager.PERMISSION_GRANTED
        config.text = "Registered: ${if (s == null) "NO" else "YES"} | SMS Permission: ${if (granted) "GRANTED" else "NOT GRANTED"}"
        enableBtn.text = if (s?.enabled == true) "STOP forwarding bank SMS" else "ENABLE forwarding bank SMS"
        status.text = "Last activity: ${RelayStatus.last(this)}"
    }
    override fun onResume() { super.onResume(); if (::status.isInitialized) refresh() }
    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, results: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, results)
        if (requestCode == smsPermissionRequest) refresh()
    }
    private fun toast(message: String) = Toast.makeText(this, message, Toast.LENGTH_LONG).show()
    private fun error(message: String) = AlertDialog.Builder(this).setTitle("Setup required")
        .setMessage(message).setPositiveButton("OK", null).show()
}
