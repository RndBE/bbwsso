<?php
class M_inputdata extends CI_Model{
	function __construct()
	{
		parent::__construct();
		$this->db = $this->load->database('default', true);
	}

	/**
	 * Teruskan bacaan yang baru masuk ke SIHKA (uid = id_logger). Dipanggil dari tiga jalur insert
	 * data logger di bawah (AWR/ARR, AFMR, AWLR); sinkron/FTP (insert_ftp) sengaja tidak ikut.
	 *
	 * Logger didahulukan, forwarder tidak boleh mengganggu penyimpanan data:
	 *  - semua kode di sini dibungkus try/catch: apa pun yang salah tidak sampai ke jalur simpan data;
	 *  - pengiriman jalan di shutdown, sesudah logger dapat balasan (FPM), dengan timeout pendek;
	 *  - pemutus sirkuit: SIHKA gagal atau lambat -> forward dilewati JEDA_DETIK (bacaan itu tidak
	 *    dikirim ulang), supaya worker FPM yang terbatas tidak habis tertahan menunggu SIHKA.
	 * Kegagalan dicatat lewat error_log() (log_threshold CI = 0, jadi log_message tidak menulis apa-apa)
	 * dengan awalan "SIHKA", tidak diulang.
	 */
	private function _teruskan_sihka($data)
	{
		try {
			$this->load->library('sihka');
			if (!isset($data['code_logger']) || !in_array((string) $data['code_logger'], Sihka::$logger, true)) {
				return;
			}
			$jeda = APPPATH . 'cache/sihka_jeda';
			if (Sihka::sedang_jeda($jeda)) {
				return;
			}
			$db = $this->db;
			register_shutdown_function(function () use ($db, $data, $jeda) {
				ignore_user_abort(true);
				if (function_exists('fastcgi_finish_request')) {
					fastcgi_finish_request();
				}
				try {
					$id = (string) $data['code_logger'];
					$logger = $db->select('t_logger.id_logger, t_lokasi.nama_lokasi')
						->from('t_logger')
						->join('t_lokasi', 't_lokasi.idlokasi = t_logger.lokasi_logger')
						->where('t_logger.id_logger', $id)
						->get()->row_array();
					if (!$logger) {
						return;
					}
					$params = $db->where('logger_id', $id)->get('parameter_sensor')->result_array();
					$payload = Sihka::payload($logger, $params, $data);
					if (!$payload['sensor']) {
						return;
					}
					$host = Sihka::host();
					$mulai = microtime(true);
					$key = Sihka::ambil_key($host);
					if ($key === null) {
						Sihka::mulai_jeda($jeda);
						error_log("SIHKA $id: gagal ambil key dari $host, jeda " . Sihka::JEDA_DETIK . ' dtk');
						return;
					}
					list($kode, $body) = Sihka::kirim($host, $key, $payload);
					$lama = microtime(true) - $mulai;
					if ($kode < 200 || $kode >= 300) {
						Sihka::mulai_jeda($jeda);
						error_log("SIHKA $id {$data['waktu']}: HTTP $kode $body, jeda " . Sihka::JEDA_DETIK . ' dtk');
					} elseif ($lama > Sihka::LAMBAT_DETIK) {
						Sihka::mulai_jeda($jeda);
						error_log(sprintf('SIHKA %s: lambat %.1f dtk, jeda %d dtk', $id, $lama, Sihka::JEDA_DETIK));
					}
				} catch (Throwable $e) {
					error_log('SIHKA ' . $e->getMessage());
				}
			});
		} catch (Throwable $e) {
			error_log('SIHKA ' . $e->getMessage());
		}
	}

	function cek_sinkron($data)
	{
		$this->db->insert('cek_sinkron',$data);
		return;

	}

	function add_sinkron($data)
	{
		$this->db->insert('cek_sinkron',$data);
		return;

	}

	function update_sinkron($idlogger,$tanggal,$jam,$datasinkron)
	{
		$this->db->where('idlogger',$log_id);
		$this->db->where('tanggal',$tanggal);
		$this->db->where('jam',$jam);
		$this->db->update('cek_sinkron',$datasinkron);
		return;
	}
	########################## Buat ARR #####################

	function add_awr($data,$tabel)
	{
		$this->db->insert($tabel,$data);
		$this->_teruskan_sihka($data);
		return;
	}
	function update_tempawr($idlogger,$data,$tabel)
	{
		$this->db->where('code_logger',$idlogger);
		$this->db->update($tabel,$data);
		return;

	}
	
	########################## Buat AFMR #####################

	function add_afmr($data,$tabel)
	{
		$this->db->insert($tabel,$data);
		$this->_teruskan_sihka($data);
		return;
	}
	function update_tempafmr($idlogger,$data)
	{
		$this->db->where('code_logger',$idlogger);
		$this->db->update('temp_afmr',$data);
		return;

	}

	########################## Buat AWLR #####################
	function add_awlr($data)
	{
		$this->db->insert('awlr',$data);
		return;
	}
	
	function add_awlr2($data,$tabel)
	{
		$this->db->insert($tabel,$data);
		$this->_teruskan_sihka($data);
		return;
	}
	function update_tempawlr($idlogger,$data)
	{
		$this->db->where('code_logger',$idlogger);
		$this->db->update('temp_awlr',$data);
		return;

	}

	########################## Buat ARR #####################

	function add_arr($data)
	{
		$this->db->insert('arr',$data);
		return;
	}

	function update_arr($data)
	{
		$this->db->where('code_logger',$this->input->post('id_alat'));
		$this->db->update('temp_arr',$data);		
	}
	
		/* function update_risetJWT($data)
	{
		$this->db->where('no',$this->input->post('id_alat'));
		$this->db->update('temp_arr',$data);		
	} */

	#################### CRUD #########################################
	function edit_data_awlr($where,$table){		
		return $this->db->get_where($table,$where);
	}

	function update_data_awlr_crud($where,$data,$table){
		//echo $data;
		$this->db->where($where);
		$this->db->update($table,$data);
	}	

	function hapus_awlr($where,$table){
		$this->db->where($where);
		$this->db->delete($table);
	}

	function edit_data_arr($where,$table){		
		return $this->db->get_where($table,$where);
	}

	function update_data_arr_crud($where,$data,$table){
		//echo $data;
		$this->db->where($where);
		$this->db->update($table,$data);
	}	

	function hapus_arr($where,$table){
		$this->db->where($where);
		$this->db->delete($table);
	}

	function update_sn($idlogger,$data)
	{
		$this->db->where('logger_id',$idlogger);
		$this->db->update('t_informasi',$data);
		return;

	}


	########### input SInkron  ###############
	function insert_ftp($data,$tabel) {
		$this->db->insert($tabel, $data);
		return;
	}

	function update_set($id,$data)
	{
		$this->db->where('idlogger', $id);
		$this->db->update('set_sinkronisasi',$data);
	}
	################################ END ###########################


	function add_baterai($data)
	{
		$this->db->insert('baterai',$data);
		return;
	}

	function update_baterai($data)
	{
		$this->db->where('code_logger',$this->input->post('id_alat'));
		$this->db->update('temp_baterai',$data);		
	}
	

	
}