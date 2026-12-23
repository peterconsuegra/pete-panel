<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use App\Models\Site;
use App\Services\PeteOption;

class Backup extends Model
{
    //
	
	public function delete_backup(){	
	  $backup_file = $this->get_backup_file();
	  if (is_file($backup_file) && ! File::delete($backup_file)) {
		  throw new \RuntimeException("The backup file could not be deleted: {$backup_file}");
	  }
	  $this->delete();
	}

	public function file_path(){
		return $this->get_backup_file();
	}
	
	public function get_backup_file(){
		$base_path = base_path();
		$backup_file = $base_path."/backups/$this->name/".$this->file_name;
		return $backup_file;	
	}
	
	
}
